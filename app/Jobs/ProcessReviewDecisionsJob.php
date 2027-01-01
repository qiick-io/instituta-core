<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ConfirmReviewDecisionsAction;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ReviewEntryInterruptedException;
use App\Models\ReviewDecisionSet;
use App\Services\Authorization\BrainAuthorizationMemoService;
use DateTimeInterface;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Continues a signed-off review from its persisted entry results. */
final class ProcessReviewDecisionsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int RECOVERY_AFTER_SECONDS = 600;

    public int $uniqueFor = self::RECOVERY_AFTER_SECONDS;

    /** Retries after a lost connection wait this long, so they outlast a database restart instead of failing during it. */
    public const array DISCONNECT_BACKOFF_SECONDS = [30, 60, 120, 300];

    private const int RETRY_FOR_MINUTES = 60;

    // One chunk applies in one transaction. It stays below the database queue reservation of 360 seconds.
    public int $timeout = 240;

    /** Without a lost connection, three failures end the job in failed_jobs. */
    public int $maxExceptions = 3;

    public int $backoff = 30;

    /**
     * Attempts that a lost connection interrupted while the database could not take them back, by entry ID.
     * The worker process returns them before its next delivery, so a restart does not use up an entry.
     *
     * @var array<string, int>
     */
    private static array $pendingAttemptReturns = [];

    public function __construct(public readonly string $setId) {}

    public function uniqueId(): string
    {
        return $this->setId;
    }

    /** Lost connections release the job instead of counting as failures, so the attempts are bounded by time. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_FOR_MINUTES);
    }

    public function handle(ConfirmReviewDecisionsAction $confirm): void
    {
        // Buffered activity could be lost if the worker dies after the result commits.
        $isBuffered = config('activitylog.buffer.enabled');
        config(['activitylog.buffer.enabled' => false]);

        try {
            self::returnPendingAttempts($confirm);
            $hasMore = BrainAuthorizationMemoService::forOperation(fn (): bool => $confirm->processChunk($this->setId));
        } catch (Throwable $exception) {
            if ($exception instanceof ReviewEntryInterruptedException) {
                self::$pendingAttemptReturns = [...self::$pendingAttemptReturns, ...$exception->unreturnedAttempts];
            } elseif (! app(LostConnectionDetector::class)->causedByLostConnection($exception->getPrevious() ?? $exception)) {
                throw $exception;
            }

            // Committed entry results are the checkpoint. Laravel reconnects on the next query outside a transaction.
            $this->release(self::DISCONNECT_BACKOFF_SECONDS[min($this->attempts(), count(self::DISCONNECT_BACKOFF_SECONDS)) - 1]);

            return;
        } finally {
            config(['activitylog.buffer.enabled' => $isBuffered]);
        }

        if ($hasMore) {
            self::dispatch($this->setId);
        }
    }

    private static function returnPendingAttempts(ConfirmReviewDecisionsAction $confirm): void
    {
        foreach (self::$pendingAttemptReturns as $entryId => $attempt) {
            $confirm->returnInterruptedAttempt($entryId, $attempt);
            unset(self::$pendingAttemptReturns[$entryId]);
        }
    }

    /**
     * The queue writes failed_jobs through the database that may be the cause. A log line outside it keeps the
     * failure visible, and the scheduled recovery below still continues the set from its committed entries.
     */
    public function failed(?Throwable $exception): void
    {
        Log::critical('A review decision job failed. The scheduled recovery will continue the set.', [
            'decision_set_id' => $this->setId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    /** Recover missing dispatches and finish abandoned sets even if the queue is unavailable. */
    public static function resumeInterrupted(): void
    {
        ReviewDecisionSet::query()->useWritePdo()->whereIn('state', [ReviewDecisionSetStateEnum::Queued, ReviewDecisionSetStateEnum::Processing])
            ->where(static fn ($sets) => $sets->where('updated_at', '<=', now()->subSeconds(self::RECOVERY_AFTER_SECONDS))
                ->orWhere('expires_at', '<=', now())
                ->orWhere('confirmed_at', '<=', now()->subMinutes(ReviewDecisionSet::LIFETIME_MINUTES)))
            ->select(['id', 'state', 'expires_at', 'confirmed_at'])->eachById(static function (ReviewDecisionSet $set): void {
                rescue(static function () use ($set): void {
                    if ($set->hasReachedApplicationDeadline()) {
                        app(ConfirmReviewDecisionsAction::class)->finishExpired($set);

                        return;
                    }

                    self::dispatch($set->id);
                });
            });
    }
}
