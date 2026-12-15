<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\QueueSourceSyncAction;
use App\Jobs\RewriteSourceScopeJob;
use App\Jobs\SyncSourceJob;
use App\Models\Source;
use App\Services\SourceSyncScheduleService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Queues a sync for every source whose interval has passed. The scheduler runs it every
 * minute (`routes/console.php`); a source still at the indexed commit costs only a fetch.
 */
#[AsCommand(name: 'instituta:sync-due')]
class InstitutaSyncDueCommand extends Command
{
    protected $signature = 'instituta:sync-due';

    protected $description = 'Queue syncs for sources whose sync interval has passed';

    public function handle(SourceSyncScheduleService $schedule, QueueSourceSyncAction $queueSync): int
    {
        // Recover an accepted move if dispatch or a worker died before clearing its marker.
        $staleMoves = Source::query()->useWritePdo()->whereNotNull('scope_rewrite_id')
            ->whereNull('scope_rewrite_failed_reason')
            ->where('updated_at', '<=', now()->subSeconds(RewriteSourceScopeJob::STALE_AFTER_SECONDS));
        foreach ($staleMoves->lazyById() as $source) {
            if ($source->scope_rewrite_id !== null) {
                RewriteSourceScopeJob::dispatch($source->id, $source->scope_rewrite_id);
            }
        }

        $dueSources = $schedule->dueSources(now());

        foreach ($dueSources as $source) {
            SyncSourceJob::dispatch($source->id, isForced: false);
        }

        $staleBefore = now()->subSeconds(SyncSourceJob::UNIQUE_FOR_SECONDS);
        foreach ($schedule->stalledSources($staleBefore) as $source) {
            $queueSync->execute($source, staleBefore: $staleBefore);
        }

        $this->info(sprintf('Queued %d due source sync(s).', $dueSources->count()));

        return self::SUCCESS;
    }
}
