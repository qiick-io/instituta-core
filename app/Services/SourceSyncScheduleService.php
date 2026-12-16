<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SyncStatusEnum;
use App\Models\Source;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Decides which sources the scheduler re-syncs (#199): those with a sync interval whose last
 * sync (successful or failed) is older than that interval, and that are not syncing now.
 */
final class SourceSyncScheduleService
{
    /**
     * @return Collection<int, Source>
     */
    public function dueSources(CarbonInterface $now): Collection
    {
        return Source::query()
            ->syncable()
            ->where('ingest_state', 'active')
            ->whereNull('scope_rewrite_id')
            ->whereNotNull('sync_interval_minutes')
            ->whereNotIn('sync_status', [SyncStatusEnum::Syncing, ...SyncStatusEnum::AWAITING_WORKER])
            ->orderBy('last_synced_at')
            ->get()
            ->filter(fn (Source $source): bool => $source->last_synced_at === null
                || $source->last_synced_at->lessThanOrEqualTo($now->copy()->subMinutes((int) $source->sync_interval_minutes)))
            ->values();
    }

    /**
     * Manual requests can stall too, so recovery is independent of the sync interval.
     *
     * @return Collection<int, Source>
     */
    public function stalledSources(CarbonInterface $staleBefore): Collection
    {
        return Source::query()->useWritePdo()->syncable()->whereNull('scope_rewrite_id')->whereIn('sync_status', SyncStatusEnum::AWAITING_WORKER)
            ->where(fn ($sources) => $sources->where('updated_at', '<=', $staleBefore)->orWhereNull('updated_at'))
            ->get();
    }
}
