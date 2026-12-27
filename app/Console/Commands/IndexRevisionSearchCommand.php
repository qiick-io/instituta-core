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
        $total = $index->backfill(fn (int $count) => $this->line("Indexed {$count} revisions."));
        $this->info("Revision search index complete: {$total} revisions indexed in this run.");

        return self::SUCCESS;
    }
}
