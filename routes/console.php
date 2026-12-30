<?php

declare(strict_types=1);

use App\Actions\EraseActivityAction;
use App\Actions\ForgetAdminChangeDetailsAction;
use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\PurgeActivityAction;
use App\Actions\UploadNativeDocumentAction;
use App\Actions\WithdrawUnsupportedGapDraftsAction;
use App\Jobs\PrepareGapReviewDecisionsJob;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\ReviewDecisionSet;
use App\Services\InstanceHealthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Name every closure: Excubia identifies a task by its name and cron expression and refuses a report with two equal ones.
// Scheduled here, with laravel-audit's own schedule off, to record each result.
Schedule::call(fn () => app(PurgeActivityAction::class)->execute())->dailyAt('03:00')->timezone('UTC')->name('activity:purge')->withoutOverlapping(5)->onOneServer();
Schedule::call(fn () => app(EraseActivityAction::class)->resume())->hourly()->name('activity:resume-erasures')->onOneServer();
Schedule::command('instituta:prune-client-exports')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-notifications')->daily();
Schedule::call(fn () => app(UploadNativeDocumentAction::class)->pruneDeliveries())->daily()->name('uploads:prune-deliveries')->onOneServer();
Schedule::command('model:prune', ['--model' => [ReviewDecisionSet::class]])->daily()->onOneServer()->withoutOverlapping();
Schedule::call(PrepareGapReviewDecisionsJob::resumeInterrupted(...))->everyMinute()->name('review:resume-preparation')->onOneServer()->withoutOverlapping();
Schedule::call(ProcessReviewDecisionsJob::resumeInterrupted(...))->everyMinute()->name('review:resume-decisions')->onOneServer()->withoutOverlapping();
Schedule::command('instituta:roll-up-brain-stats')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-brain-stats')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:prune-oauth-tokens')->daily()->onOneServer()->withoutOverlapping();
// failed_jobs keeps encrypted contract-audit replay payloads until retry or this prune.
Schedule::command('queue:prune-failed', ['--hours' => 168])->daily()->name('queue:prune-failed')->onOneServer()->withoutOverlapping();
Schedule::command('instituta:notify-expiring-keys')->daily();
Schedule::command('instituta:notify-expiring-git-credentials')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('instituta:sync-due')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->expireBatches())->everyMinute()->name('idempotency:expire-batches');
Schedule::call(fn () => app(ForgetIdempotencyKeysAction::class)->forgetUnusableReplays())->everyMinute()->name('idempotency:forget-unusable-replays');
Schedule::call(fn () => app(ForgetAdminChangeDetailsAction::class)->execute())->everyMinute()->name('admin-changes:forget-details');
// Removals withdraw drafts right after they commit. This catches one that was interrupted.
Schedule::call(fn () => app(WithdrawUnsupportedGapDraftsAction::class)->execute())->everyMinute()->name('gaps:withdraw-unsupported-drafts');
Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');

if (config('instituta.snapshot_retention.schedule', true)) {
    Schedule::command('instituta:prune-vault-history')->daily()->onOneServer()->withoutOverlapping();
}
