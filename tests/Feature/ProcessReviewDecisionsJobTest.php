<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Jobs\ProcessReviewDecisionsJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** @param Closure(): never $failure */
function failFirstReviewStatement(Closure $failure): void
{
    $isFailing = true;
    DB::connection()->beforeExecuting(static function () use (&$isFailing, $failure): void {
        if ($isFailing) {
            $isFailing = false;
            $failure();
        }
    });
}

it('releases the job for later after a lost connection instead of failing it', function (): void {
    failFirstReviewStatement(static fn () => throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));
    $job = (new ProcessReviewDecisionsJob((string) Str::uuid7()))->withFakeQueueInteractions();

    $job->handle(app(ConfirmReviewDecisionsAction::class));

    $job->assertReleased(ProcessReviewDecisionsJob::DISCONNECT_BACKOFF_SECONDS[0]);
    // The connection is still usable for the next delivery.
    expect(DB::scalar('select 1'))->toBe(1)->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(59)->getTimestamp());
});

it('fails on any other error so failed_jobs and the log show it', function (): void {
    failFirstReviewStatement(static fn () => throw new RuntimeException('Unexpected'));
    $job = (new ProcessReviewDecisionsJob((string) Str::uuid7()))->withFakeQueueInteractions();

    expect(fn () => $job->handle(app(ConfirmReviewDecisionsAction::class)))->toThrow(RuntimeException::class, 'Unexpected');
    $job->assertNotReleased();

    $log = Log::spy();
    $job->failed(new RuntimeException('Unexpected'));
    $log->shouldHaveReceived('critical')->once()->withArgs(static fn (string $message, array $context): bool => $context['decision_set_id'] === $job->setId);
});
