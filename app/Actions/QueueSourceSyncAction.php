<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Source;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/** Records queued status only when the uniqueness lock and queue both accept the job. */
final class QueueSourceSyncAction
{
    public function execute(Source $source, ?string $trustPromotionId = null, bool $shouldRebuild = false, ?CarbonInterface $staleBefore = null): void
    {
        DB::afterCommit(function () use ($source, $trustPromotionId, $shouldRebuild, $staleBefore): void {
            $this->dispatchNow($source, $trustPromotionId, $shouldRebuild, $staleBefore);
        });
    }

    /**
     * Says whether this call queued the sync: false means a sync already holds the uniqueness lock,
     * or the source is gone. An optional write audit runs under the source lock before dispatch.
     */
    public function dispatchNow(
        Source $source,
        ?string $trustPromotionId = null,
        bool $shouldRebuild = false,
        ?CarbonInterface $staleBefore = null,
        ?Closure $beforeDispatch = null,
    ): bool {
        $job = (new SyncSourceJob($source->id, trustPromotionId: $trustPromotionId, shouldRebuild: $shouldRebuild))->beforeCommit();
        $locks = new UniqueLock(Cache::store());

        if (! $locks->acquire($job)) {
            return false;
        }

        try {
            // Synchronous imports need their own bounded transactions.
            $isSynchronous = Queue::connection()::class === SyncQueue::class;
            $dispatch = fn (): bool => $this->dispatch($job, $staleBefore, $isSynchronous, $beforeDispatch);
            $hasDispatched = $isSynchronous ? $dispatch() : DB::transaction($dispatch);
        } catch (Throwable $exception) {
            $locks->release($job);

            throw $exception;
        }

        if (! $hasDispatched) {
            $locks->release($job);
        }

        return $hasDispatched;
    }

    /** The async worker must wait for the status write before advancing the source. */
    private function dispatch(SyncSourceJob $job, ?CarbonInterface $staleBefore, bool $isSynchronous, ?Closure $beforeDispatch): bool
    {
        $sources = Source::query()->useWritePdo()->syncable();
        $current = ($isSynchronous ? $sources : $sources->lockForUpdate())->find($job->sourceId);

        if ($current === null || ($staleBefore !== null && (
            ! $current->sync_status->isAwaitingWorker() || $current->updated_at?->greaterThan($staleBefore)
        ))) {
            return false;
        }

        if (! $isSynchronous && ! $current->sync_status->isActive()) {
            $current->update(['sync_status' => SyncStatusEnum::Queued]);
        } elseif (! $isSynchronous && $staleBefore !== null) {
            $current->touch();
        }

        // Store status and any required audit before sending the job to a potentially external queue.
        $beforeDispatch?->__invoke();
        Bus::dispatch($job);

        return true;
    }
}
