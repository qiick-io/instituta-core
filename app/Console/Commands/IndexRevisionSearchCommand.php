<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RevisionSearchIndexService;
use Illuminate\Console\Command;

/** Indexes every revision without complete words: older revisions, failed writes and those of a rolled-back release. Safe to stop and rerun. */
final class IndexRevisionSearchCommand extends Command
{
    protected $signature = 'instituta:index-revision-search';

    protected $description = 'Index the words of existing item revisions for pinned search, in resumable batches';

    public function handle(RevisionSearchIndexService $index): int
    {
        $total = 0;
        ['indexed' => $indexed, 'remaining' => $remaining] = $index->backfill(function (int $count) use (&$total): void {
            $total += $count;
            $this->line("Indexed {$total} revisions.");
        });

        if ($remaining > 0) {
            $this->error("Indexed {$indexed} revisions. {$remaining} revisions are still not indexed and pinned search scans them. Check the log and run the command again.");

            return self::FAILURE;
        }

        $this->info("Revision search index complete: {$indexed} revisions indexed in this run.");

        return self::SUCCESS;
    }
}
