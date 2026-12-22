<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RollUpBrainUsageAction;
use Illuminate\Console\Command;

/** Refreshes today's brain usage totals and closes the days before it. */
final class InstitutaRollUpBrainStatsCommand extends Command
{
    protected $signature = 'instituta:roll-up-brain-stats';

    protected $description = 'Summarise brain calls into daily usage totals';

    public function handle(RollUpBrainUsageAction $rollUp): int
    {
        $this->info("Rolled up {$rollUp->execute()} day(s).");

        return self::SUCCESS;
    }
}
