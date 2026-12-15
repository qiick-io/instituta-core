<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Search\MysqlKeywordIndexService;
use Illuminate\Console\Command;

/** Rebuilds the MySQL search projection without changing indexed source records. */
final class IndexMysqlKeywordsCommand extends Command
{
    protected $signature = 'instituta:index-mysql-keywords';

    protected $description = 'Build and activate the MySQL keyword search index from existing sections';

    public function handle(MysqlKeywordIndexService $index): int
    {
        if (! $index->isInstalled()) {
            $this->error('This command requires the MySQL keyword index migration.');

            return self::FAILURE;
        }

        $index->rebuild();
        $this->info('MySQL keyword index rebuilt.');

        return self::SUCCESS;
    }
}
