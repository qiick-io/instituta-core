<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PruneVaultHistoryAction;
use Illuminate\Console\Command;

/** Runs bounded retention for agent sessions and historical snapshot memberships. */
final class InstitutaPruneVaultHistoryCommand extends Command
{
    protected $signature = 'instituta:prune-vault-history {--dry-run : Count records eligible for pruning}';

    protected $description = 'Prune expired agent handles and old unpinned vault memberships';

    public function handle(PruneVaultHistoryAction $prune): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $counts = $prune->execute($isDryRun);
        $verb = $isDryRun ? 'Would prune' : 'Pruned';
        $this->info("{$verb} {$counts['sessions']} sessions and {$counts['snapshots']} snapshots.");

        return self::SUCCESS;
    }
}
