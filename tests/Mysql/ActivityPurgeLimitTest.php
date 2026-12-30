<?php

declare(strict_types=1);

use App\Actions\PurgeActivityAction;
use App\Models\Activity;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

/** Read past Laravel, so that the look itself does not change the limits. */
function databaseTimeLimits(): array
{
    DB::connection()->reconnectIfMissingConnection();

    return DB::connection()->getPdo()->query(DB::getDriverName() === 'pgsql'
        ? "select current_setting('statement_timeout') as statement_limit, current_setting('lock_timeout') as row_lock"
        : 'select @@session.max_execution_time as statement_limit, @@session.innodb_lock_wait_timeout as row_lock, @@session.lock_wait_timeout as metadata_lock',
    )->fetch(PDO::FETCH_ASSOC);
}

function skipUnlessMysql(): void
{
    if (DB::getDriverName() !== 'mysql') {
        test()->markTestSkipped('SQLite has no lock waits or session limits.');
    }
}

function blockerConnection(): Connection
{
    config(['database.connections.blocker' => config('database.connections.'.DB::getDefaultConnection())]);
    test()->beforeApplicationDestroyed(static fn () => DB::purge('blocker'));

    return DB::connection('blocker');
}

it('gives up on a locked entry without limiting the release of the purge lock on the same connection', function (string $lockTable): void {
    $isPostgres = DB::getDriverName() === 'pgsql';

    if ($lockTable === 'ACTIVITY_LOG' ? ! $isPostgres : DB::getDriverName() === 'sqlite') {
        $this->markTestSkipped('Needs lock waits, and for ACTIVITY_LOG table names that differ only by case.');
    }

    config(['cache.stores.database.lock_table' => $lockTable]);

    if ($lockTable !== 'cache_locks') {
        DB::statement($isPostgres ? "create table \"{$lockTable}\" (like cache_locks including all)" : "create table {$lockTable} like cache_locks");
    }
    $id = expiredActivity();
    $before = databaseTimeLimits();
    $duringPurge = $atLockRelease = [];
    DB::listen(function (QueryExecuted $query) use (&$duringPurge, &$atLockRelease, $lockTable): void {
        if (preg_match('/^select distinct .log_name/', $query->sql) === 1) {
            $duringPurge[] = databaseTimeLimits();
        } elseif (preg_match("/^delete from .{$lockTable}. where .*owner/", $query->sql) === 1) {
            $atLockRelease[] = databaseTimeLimits();
        }
    });
    $blocker = blockerConnection();
    $blocker->beginTransaction();
    $blocker->table('activity_log')->where('id', $id)->lockForUpdate()->first();
    $startedAt = hrtime(true);

    try {
        expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(QueryException::class);
    } finally {
        $blocker->rollBack();
    }

    // laravel-audit rechecks the rows in a transaction it tries three times, each giving up after the 5 second row lock wait.
    expect((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(20)
        ->and($duringPurge)->toBe([$isPostgres ? ['statement_limit' => '10s', 'row_lock' => '5s'] : ['statement_limit' => 10000, 'row_lock' => 5, 'metadata_lock' => 5]])
        ->and($atLockRelease)->toBe([$before])
        ->and(databaseTimeLimits())->toBe($before)
        ->and(DB::table($lockTable)->count())->toBe(0)
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'deletedRows' => null]);

    app(PurgeActivityAction::class)->execute();
    expect(DB::table('activity_log')->where('id', $id)->exists())->toBeFalse();
})->with(['cache_locks', 'activity_log_locks', 'ACTIVITY_LOG']);

it('reports why the purge failed when its outcome cannot be recorded either', function (): void {
    skipUnlessMysql();
    $id = expiredActivity();
    $before = databaseTimeLimits();
    Log::spy();
    $blocker = blockerConnection();
    $blocker->unprepared('lock tables activity_log write');
    $startedAt = hrtime(true);

    try {
        expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(QueryException::class);
    } finally {
        $blocker->unprepared('unlock tables');
    }

    // Five seconds for the purge and five for its outcome.
    expect((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(15)
        ->and(databaseTimeLimits())->toBe($before);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'could not be recorded') && $context['is_successful'] === false);

    app(PurgeActivityAction::class)->execute();
    expect(DB::table('activity_log')->where('id', $id)->exists())->toBeFalse();
});

/** Every log entry fails, because the file it should go to is a directory. */
function breakApplicationLog(): void
{
    config(['logging.default' => 'broken', 'logging.channels.broken' => ['driver' => 'single', 'path' => storage_path()]]);
    expect(static fn () => Log::error('probe'))->toThrow(UnexpectedValueException::class);
}

it('keeps the error of the purge when neither its outcome nor a log entry can be written', function (): void {
    expiredActivity();
    breakApplicationLog();
    Activity::creating(static fn (): never => throw new RuntimeException('no outcome entry'));
    config(['cache.default' => 'array']);

    expect(fn () => app(PurgeActivityAction::class)->execute())->toThrow(InvalidArgumentException::class, 'CACHE_STORE');
});
