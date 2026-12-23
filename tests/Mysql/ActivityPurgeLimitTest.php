<?php

declare(strict_types=1);

use App\Actions\PurgeActivityAction;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

// Here because a live purge with an entry limit refuses to run inside the transaction of the default suites.
it('records whether the entry limit is unmet or the run only stopped at its budget', function (int $rowsPerRun, int $deletedRows, bool $isOverLimit): void {
    useSharedLockStore();
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 1000, 'activity_keep_latest' => 0, 'activity_max_rows' => 1]);
    config(['audit.prune.max_rows_per_run' => $rowsPerRun]);
    DB::table('activity_log')->delete();

    // Three may be deleted, and two are too young although they exceed the limit.
    foreach ([900, 800, 700, 10, 5] as $ageInDays) {
        activity('default')->log("age-{$ageInDays}");
        DB::table('activity_log')->where('description', "age-{$ageInDays}")->update(['created_at' => now('UTC')->subDays($ageInDays)]);
    }

    app(PurgeActivityAction::class)->execute();

    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => $deletedRows, 'isOverLimit' => $isOverLimit]);
})->with([
    'complete run' => [100, 3, true],
    'stopped at the budget' => [1, 1, false],
]);

/** Leaves one entry in the log, which the purge may delete. */
function expiredActivity(): int
{
    useSharedLockStore();
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    DB::table('activity_log')->delete();
    activity('default')->log('expired');
    DB::table('activity_log')->update(['created_at' => now('UTC')->subDays(400)]);

    return (int) DB::table('activity_log')->value('id');
}

function databaseTimeLimits(): array
{
    return (array) DB::selectOne('select @@session.max_execution_time as statement_limit, @@session.innodb_lock_wait_timeout as row_lock, @@session.lock_wait_timeout as metadata_lock');
}

it('starts no query on the activity log after the deadline and still releases the purge lock', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('The time limits apply to MySQL and PostgreSQL.');
    }

    $id = expiredActivity();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $purge = new PurgeActivityAction(app(ActivityRetentionService::class), function () use (&$queries): int {
        // The first look at the log takes longer than the whole run may.
        return array_any($queries, static fn (string $sql): bool => str_contains($sql, 'distinct')) ? 31_000_000_000 : 0;
    });

    expect(fn () => $purge->execute())->toThrow(RuntimeException::class, 'time limit');

    expect(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'delete from `activity_log`')))->toBe([])
        ->and(DB::table('activity_log')->where('id', $id)->exists())->toBeTrue()
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'deletedRows' => null]);

    app(PurgeActivityAction::class)->execute();
    expect(DB::table('activity_log')->where('id', $id)->exists())->toBeFalse();
});

it('gives up on a locked entry, restores the session limits and lets the next run continue', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('The time limits apply to MySQL and PostgreSQL.');
    }

    $id = expiredActivity();
    $before = databaseTimeLimits();
    $during = null;
    DB::listen(function (QueryExecuted $query) use (&$during): void {
        if ($during === null && str_contains($query->sql, 'distinct')) {
            $during = [];
            $during = databaseTimeLimits();
        }
    });
    config(['database.connections.blocker' => config('database.connections.'.DB::getDefaultConnection())]);
    $blocker = DB::connection('blocker');
    $blocker->beginTransaction();
    $blocker->table('activity_log')->where('id', $id)->lockForUpdate()->first();
    $startedAt = hrtime(true);

    try {
        expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(RuntimeException::class, 'time limit');
    } finally {
        $blocker->rollBack();
        DB::purge('blocker');
    }

    expect((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(8)
        ->and($during)->toBe(['statement_limit' => 8000, 'row_lock' => 2, 'metadata_lock' => 2])
        ->and(databaseTimeLimits())->toBe($before)
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false]);

    app(PurgeActivityAction::class)->execute();
    expect(DB::table('activity_log')->where('id', $id)->exists())->toBeFalse();
});
