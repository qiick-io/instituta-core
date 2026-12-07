<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/** Publishes a queued status before a worker can start the requested sync. */
final class QueueSourceSyncAction
{
    public function execute(Source $source, ?string $trustPromotionId = null): void
    {
        DB::transaction(function () use ($source, $trustPromotionId): void {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);

            if (! $current->sync_status->isActive()) {
                $current->update(['sync_status' => SyncStatusEnum::Queued]);
            }

            DB::afterCommit(fn () => SyncSourceJob::dispatch($current->id, trustPromotionId: $trustPromotionId));
        }, attempts: 3);
    }
}
