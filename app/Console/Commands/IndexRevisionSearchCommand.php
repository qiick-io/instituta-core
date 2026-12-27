<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RevisionSearchIndexService;
use Illuminate\Console\Command;

/** Backfills the words of revisions published before the index existed. Safe to stop and rerun. */
final class IndexRevisionSearchCommand extends Command
{
    protected $signature = 'instituta:index-revision-search';

    protected $description = 'Index the words of existing item revisions for pinned search, in resumable batches';

    public function handle(RevisionSearchIndexService $index): int
    {
        $total = 0;
        $hasRebuilt = $index->rebuild(function (int $count) use (&$total): void {
            $total += $count;
            $this->line("Indexed {$total} revisions.");
        });
        $this->info($hasRebuilt ? 'Revision search index ready.' : 'Revision search index is already ready.');

        return self::SUCCESS;
    }
}
