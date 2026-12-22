<?php

declare(strict_types=1);

use App\Actions\EraseActivityAction;
use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RecordActivityPurgeAction;
use App\Actions\WithdrawUnsupportedGapDraftsAction;
use App\Services\InstanceHealthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Stringable;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The purge of laravel-audit with the policy of Settings → General, which AppServiceProvider applies when
// the command starts. Scheduled here, with the package's own schedule off, to record each result.
$activityPurge = Schedule::command('audit:prune')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping()->onOneServer();
$activityPurge->thenWithOutput(fn (Stringable $output) => app(RecordActivityPurgeAction::class)->execute($activityPurge->exitCode === 0, $output->toString()));
Schedule::call(fn () => app(EraseActivityAction::class)->resume())->daily()->name('activity:resume-held-erasures')->onOneServer();
Schedule::command('instituta:prune-client-exports')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-notifications')->daily();
Schedule::command('instituta:roll-up-brain-stats')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-brain-stats')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:notify-expiring-keys')->daily();
Schedule::command('instituta:notify-expiring-git-credentials')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:sync-due')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->expireBatches())->everyMinute();
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->forgetUnusableReplays())->everyMinute();
// Removals withdraw drafts right after they commit. This catches one that was interrupted.
Schedule::call(fn () => app(WithdrawUnsupportedGapDraftsAction::class)->execute())->everyMinute();
Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');

if (config('instituta.snapshot_retention.schedule', true)) {
    Schedule::command('instituta:prune-vault-history')->daily()->onOneServer()->withoutOverlapping();
}
