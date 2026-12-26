<?php

declare(strict_types=1);

use App\Actions\EraseActivityAction;
use App\Actions\ForgetAdminChangeDetailsAction;
use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\PurgeActivityAction;
use App\Actions\WithdrawUnsupportedGapDraftsAction;
use App\Models\ReviewDecisionSet;
use App\Services\InstanceHealthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduled here, with laravel-audit's own schedule off, to record each result.
Schedule::call(fn () => app(PurgeActivityAction::class)->execute())->dailyAt('03:00')->timezone('UTC')->name('activity:purge')->withoutOverlapping(5)->onOneServer();
Schedule::call(fn () => app(EraseActivityAction::class)->resume())->hourly()->name('activity:resume-erasures')->onOneServer();
Schedule::command('instituta:prune-client-exports')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-notifications')->daily();
Schedule::command('model:prune', ['--model' => [ReviewDecisionSet::class]])->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:roll-up-brain-stats')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-brain-stats')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-oauth-tokens')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:notify-expiring-keys')->daily();
Schedule::command('instituta:notify-expiring-git-credentials')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:sync-due')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->expireBatches())->everyMinute();
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->forgetUnusableReplays())->everyMinute();
Schedule::call(fn () => app(ForgetAdminChangeDetailsAction::class)->execute())->everyMinute();
// Removals withdraw drafts right after they commit. This catches one that was interrupted.
Schedule::call(fn () => app(WithdrawUnsupportedGapDraftsAction::class)->execute())->everyMinute();
Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');

if (config('instituta.snapshot_retention.schedule', true)) {
    Schedule::command('instituta:prune-vault-history')->daily()->onOneServer()->withoutOverlapping();
}
