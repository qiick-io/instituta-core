<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ConfirmReviewDecisionsAction;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ReviewDecisionSet;
use App\Services\Authorization\BrainAuthorizationMemoService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Continues a signed-off review from its persisted entry results. */
final class ProcessReviewDecisionsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int RECOVERY_AFTER_SECONDS = 600;

    public int $uniqueFor = self::RECOVERY_AFTER_SECONDS;

    public int $timeout = 120;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly string $setId) {}

    public function uniqueId(): string
    {
        return $this->setId;
    }

    public function handle(ConfirmReviewDecisionsAction $confirm): void
    {
        // Buffered activity could be lost if the worker dies after the result commits.
        $isBuffered = config('activitylog.buffer.enabled');
        config(['activitylog.buffer.enabled' => false]);

        try {
            $hasMore = BrainAuthorizationMemoService::forOperation(fn (): bool => $confirm->processChunk($this->setId));
        } finally {
            config(['activitylog.buffer.enabled' => $isBuffered]);
        }

        if ($hasMore) {
            self::dispatch($this->setId);
        }
    }

    /** Recover missing dispatches and finish abandoned sets even if the queue is unavailable. */
    public static function resumeInterrupted(): void
    {
        ReviewDecisionSet::query()->useWritePdo()->whereIn('state', [ReviewDecisionSetStateEnum::Queued, ReviewDecisionSetStateEnum::Processing])
            ->where('updated_at', '<=', now()->subSeconds(self::RECOVERY_AFTER_SECONDS))
            ->select(['id', 'state', 'updated_at', 'confirmed_at'])->eachById(static function (ReviewDecisionSet $set): void {
                rescue(static function () use ($set): void {
                    if ($set->hasStalled()) {
                        app(ConfirmReviewDecisionsAction::class)->finishStalled($set->id);

                        return;
                    }

                    self::dispatch($set->id);
                });
            });
    }
}
