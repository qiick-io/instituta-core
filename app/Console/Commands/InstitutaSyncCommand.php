<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\QueueSourceSyncAction;
use App\Jobs\SyncSourceJob;
use App\Models\Source;
use App\Services\SourceSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class InstitutaSyncCommand extends Command
{
    protected $signature = 'instituta:sync
        {source? : Source UUID (omit to sync every source)}
        {--queue : Dispatch SyncSourceJob instead of running inline}
        {--full : Rebuild the index and screen the source again}';

    protected $description = 'Read-only sync of registered sources into the index';

    public function handle(SourceSyncService $sync, QueueSourceSyncAction $queueSync): int
    {
        $sourceId = $this->argument('source');
        if (is_string($sourceId) && $sourceId !== '' && ! Str::isUuid($sourceId)) {
            $this->error('Source not found.');

            return self::FAILURE;
        }

        $sources = $this->resolveSources($sourceId);
        if ($sources->isEmpty()) {
            $this->warn('No sources to sync.');

            return self::SUCCESS;
        }

        $queue = (bool) $this->option('queue');
        $shouldRebuild = (bool) $this->option('full');
        $failed = 0;

        foreach ($sources as $source) {
            if ($queue) {
                SyncSourceJob::dispatch($source->id, shouldRebuild: $shouldRebuild);
                $this->line('Queued sync for '.$source->id.' ('.$source->name.')');

                continue;
            }

            $report = $sync->sync($source, shouldRebuild: $shouldRebuild);
            $source->refresh();
            $status = $source->sync_status->value;
            if (($report['reason'] ?? null) === 'source_moving') {
                $this->warn('Cannot sync '.$source->id.' while its index is moving.');
                $failed++;

                continue;
            }

            if (($report['reason'] ?? null) === 'sync_restarting') {
                $queueSync->execute($source, shouldRebuild: $shouldRebuild);
                $this->line('Requested a sync restart for '.$source->id.' ('.$source->name.')');

                continue;
            }

            if ($status === 'failed') {
                $failed++;
                $this->error('Failed '.$source->id.': '.($report['message'] ?? $report['reason'] ?? 'unknown'));

                continue;
            }

            $this->info(sprintf(
                'Synced %s (%s): %d items, commit %s',
                $source->id,
                $source->name,
                (int) ($report['items_upserted'] ?? 0),
                (string) ($report['commit'] ?? 'n/a'),
            ));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return Collection<int, Source>
     */
    private function resolveSources(?string $sourceId): Collection
    {
        if ($sourceId !== null && $sourceId !== '') {
            $source = Source::query()->syncable()->find($sourceId);
            if ($source === null) {
                $this->error('Source not found.');

                return collect();
            }

            return collect([$source]);
        }

        return Source::query()->syncable()->orderBy('created_at')->get();
    }
}
