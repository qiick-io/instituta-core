<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\SourceSyncChunkException;
use App\Jobs\Middleware\SetPermissionsTeamJobMiddleware;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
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
    public const int UNIQUE_FOR_SECONDS = 1_800;

    public int $uniqueFor = self::UNIQUE_FOR_SECONDS;

    /** A timed-out worker must settle the sync before it exits. */
    public bool $failOnTimeout = true;

    /** A promotion can wait out the 15-minute source sync lock. */
    private const int TRUST_PROMOTION_ATTEMPTS = 65;

    private const int SYNC_BUSY_RETRY_SECONDS = 15;

    private const array RECONNECTION_BACKOFF_SECONDS = [90, 180, 360, 600];

    /** Busy releases can use the promotion's longer lease without extending database failures. */
    public int $maxExceptions = 5;

    /** Older queued jobs restore the default when their payload has no promotion identifier. */
    private ?string $trustPromotionId = null;

    private bool $shouldRebuild = false;

    public function __construct(
        public readonly string $sourceId,
        public readonly bool $isForced = true,
        ?string $trustPromotionId = null,
        bool $shouldRebuild = false,
    ) {
        $this->trustPromotionId = $trustPromotionId;
        $this->shouldRebuild = $shouldRebuild;
    }

    public function uniqueId(): string
    {
        // A running sync may have published already. Each promotion needs a chance to sync after it.
        return match (true) {
            $this->trustPromotionId !== null => $this->sourceId.':'.$this->trustPromotionId,
            $this->shouldRebuild => $this->sourceId.':rebuild',
            default => $this->sourceId,
        };
    }

    public function tries(): int
    {
        return $this->trustPromotionId !== null || $this->shouldRebuild
            ? self::TRUST_PROMOTION_ATTEMPTS
            : count(self::RECONNECTION_BACKOFF_SECONDS) + 1;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return self::RECONNECTION_BACKOFF_SECONDS;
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
        $source = Source::query()->useWritePdo()->find($this->sourceId);
        if ($source === null || ($this->trustPromotionId !== null && $source->last_synced_commit !== null)) {
            return;
        }

        $jobId = $this->job?->uuid();
        if ($jobId !== null && VaultVersion::query()->useWritePdo()->where('sync_job_id', $jobId)->whereNotNull('sequence')->exists()) {
            return;
        }

        if ($source->scope_rewrite_id !== null) {
            $this->release(self::SYNC_BUSY_RETRY_SECONDS);

            return;
        }

        if (app(SourceWritePressureService::class)->isUnderPressure()) {
            $this->releaseForDatabasePressure();

            return;
        }

        $report = $sync->sync($source, $this->isForced, $this->lockOwner(), $jobId, $this->shouldRebuild);

        if (($report['reason'] ?? null) === 'database_busy') {
            $this->releaseForDatabasePressure();

            return;
        }

        if (($report['reason'] ?? null) === 'source_moving') {
            $this->release(self::SYNC_BUSY_RETRY_SECONDS);

            return;
        }

        if (($report['reason'] ?? null) === 'sync_restarting') {
            if ($this->attempts() < $this->tries() && ! $this->job instanceof SyncJob) {
                $this->release(self::SYNC_BUSY_RETRY_SECONDS);
            } else {
                // Laravel dispatches the next job after releasing this job's uniqueness lock.
                $this->prependToChain((new self($this->sourceId, $this->isForced, $this->trustPromotionId, $this->shouldRebuild))
                    ->onConnection($this->connection)->onQueue($this->queue));
            }

            return;
        }

        if (($report['is_retryable'] ?? false) === true) {
            throw new SourceSyncChunkException(
                is_string($report['phase'] ?? null) ? $report['phase'] : 'source sync',
                is_int($report['chunk'] ?? null) ? $report['chunk'] : 1,
            );
        }

        if (($report['reason'] ?? null) !== 'sync_in_progress') {
            return;
        }

        if ($this->trustPromotionId !== null || $this->shouldRebuild) {
            $this->release(self::SYNC_BUSY_RETRY_SECONDS);
        } elseif ($this->attempts() > 1 && $this->attempts() < $this->tries()) {
            // A database-backed lease can survive a restart until it expires.
            $this->release(self::RECONNECTION_BACKOFF_SECONDS[$this->attempts() - 1]);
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

    private function releaseForDatabasePressure(): void
    {
        $position = max(0, min($this->attempts() - 1, count(self::RECONNECTION_BACKOFF_SECONDS) - 1));
        $this->release(self::RECONNECTION_BACKOFF_SECONDS[$position]);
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
