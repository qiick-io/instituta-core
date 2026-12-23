<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RefreshClientTypeGroupsAction;
use App\Actions\RollUpBrainUsageAction;
use Illuminate\Console\Command;

/** Adds new brain calls to the daily usage totals. */
final class InstitutaRollUpBrainStatsCommand extends Command
{
    protected $signature = 'instituta:roll-up-brain-stats';

    protected $description = 'Add new brain calls to the daily usage totals';

    public function handle(RollUpBrainUsageAction $rollUp, RefreshClientTypeGroupsAction $groups): int
    {
        $this->info("Rolled up {$rollUp->execute()} calls.");
        $groups->execute();

        return self::SUCCESS;
    }
}
