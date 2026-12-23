<?php

declare(strict_types=1);

use App\Actions\PurgeActivityAction;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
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
