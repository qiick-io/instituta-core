<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Middleware\SetPermissionsTeamJobMiddleware;
use App\Models\Source;
use App\Services\SourceSyncService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Syncs one source in the background. Unique per source, so a burst of push webhooks or a
 * slow sync overlapping the scheduler queues one run, not many.
 *
 * `$isForced = false` (scheduler, webhook) stops after the fetch when the commit is unchanged.
 */
final class SyncSourceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds the uniqueness lock lives if a run dies without releasing it. */
    public int $uniqueFor = 600;

    /** A timed-out worker must settle the sync before it exits. */
    public bool $failOnTimeout = true;

    /** A promotion can wait out the 15-minute source sync lock. */
    private const int TRUST_PROMOTION_ATTEMPTS = 65;

    private const int SYNC_BUSY_RETRY_SECONDS = 15;

    /** Older queued jobs restore the default when their payload has no promotion identifier. */
    private ?string $trustPromotionId = null;

    public function __construct(
        public readonly string $sourceId,
        public readonly bool $isForced = true,
        ?string $trustPromotionId = null,
    ) {
        $this->trustPromotionId = $trustPromotionId;
    }

    public function uniqueId(): string
    {
        // A running sync may have published already. Each promotion needs a chance to sync after it.
        return $this->trustPromotionId === null ? $this->sourceId : $this->sourceId.':'.$this->trustPromotionId;
    }

    public function tries(): ?int
    {
        return $this->trustPromotionId === null ? null : self::TRUST_PROMOTION_ATTEMPTS;
    }

    /**
     * @return list<class-string>
     */
    public function middleware(): array
    {
        return [SetPermissionsTeamJobMiddleware::class];
    }

    public function organisationIdForPermissions(): ?string
    {
        $organisationId = Source::query()->whereKey($this->sourceId)->value('organisation_id');

        return is_string($organisationId) && $organisationId !== '' ? $organisationId : null;
    }

    public function handle(SourceSyncService $sync): void
    {
        $source = Source::query()->find($this->sourceId);
        if ($source === null || ($this->trustPromotionId !== null && $source->last_synced_commit !== null)) {
            return;
        }

        $report = $sync->sync($source, $this->isForced, $this->lockOwner());

        if ($this->trustPromotionId !== null && ($report['reason'] ?? null) === 'sync_in_progress') {
            $this->release(self::SYNC_BUSY_RETRY_SECONDS);
        }
    }

    /** Laravel rehydrates the job when handling a terminal failure. */
    public function failed(?Throwable $exception): void
    {
        $owner = $this->lockOwner();

        if ($owner !== null) {
            app(SourceSyncService::class)->recordInterruptedSync($this->sourceId, $owner);
        }
    }

    private function lockOwner(): ?string
    {
        $job = $this->job;

        if ($job === null) {
            return null;
        }

        $uuid = $job->uuid();

        return is_string($uuid) && $uuid !== '' ? $uuid.':'.$job->attempts() : null;
    }
}
