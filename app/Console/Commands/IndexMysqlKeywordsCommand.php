<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MysqlKeywordIndexService;
use Illuminate\Console\Command;

/** Rebuilds the MySQL search projection without changing indexed source records. */
final class IndexMysqlKeywordsCommand extends Command
{
    protected $signature = 'instituta:index-mysql-keywords
        {--invalidate : Reset the index before switching to code that does not maintain it}';

    protected $description = 'Build and activate the MySQL keyword search index from existing sections';

    public function handle(MysqlKeywordIndexService $index): int
    {
        if (! $index->isInstalled()) {
            $this->error('This command requires the MySQL keyword index migration.');

            return self::FAILURE;
        }

        if ($this->option('invalidate')) {
            $index->invalidate();
            $this->info('MySQL keyword index invalidated.');

            return self::SUCCESS;
        }

        $hasRebuilt = $index->rebuild(fn (int $count) => $this->line("Indexed {$count} item groups."));
        $this->info($hasRebuilt ? 'MySQL keyword index rebuilt.' : 'MySQL keyword index is already current.');

        return self::SUCCESS;
    }
}
