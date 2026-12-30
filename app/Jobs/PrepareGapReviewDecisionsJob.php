<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ValidatePreparedGapDecisionsAction;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ReviewDecisionSet;
use App\Services\Authorization\BrainAuthorizationMemoService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Validates only the gap decisions of an unconfirmed set. The job carries no reply text. */
final class PrepareGapReviewDecisionsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int RECOVERY_AFTER_SECONDS = 300;

    public int $uniqueFor = self::RECOVERY_AFTER_SECONDS;

    public int $timeout = 120;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly string $setId) {}

    public function uniqueId(): string
    {
        return $this->setId;
    }

    /** Even a sync-configured install must keep preparation outside the MCP request. */
    public static function dispatchSet(string $setId): void
    {
        $connection = config()->string('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        self::dispatch($setId)->onConnection(in_array($driver, ['sync', 'deferred'], true) ? 'background' : $connection);
    }

    public function handle(ValidatePreparedGapDecisionsAction $validate): void
    {
        if (BrainAuthorizationMemoService::forOperation(fn (): bool => $validate->execute($this->setId))) {
            self::dispatchSet($this->setId);
        }
    }

    /** Recover committed preparations whose dispatch or continuation was interrupted. */
    public static function resumeInterrupted(): void
    {
        ReviewDecisionSet::query()->useWritePdo()->where('state', ReviewDecisionSetStateEnum::Preparing)
            ->where('updated_at', '<=', now()->subSeconds(self::RECOVERY_AFTER_SECONDS))->select('id')
            ->eachById(static fn (ReviewDecisionSet $set) => rescue(static fn () => self::dispatchSet($set->id)));
    }
}
