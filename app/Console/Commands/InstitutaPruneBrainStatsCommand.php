<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ContractCall;
use App\Services\BrainUsageTotalsService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Deletes brain calls after 13 months and daily usage totals after 25. The boundary day is kept. */
final class InstitutaPruneBrainStatsCommand extends Command
{
    private const int CALL_RETENTION_MONTHS = 13;

    private const int BATCH_SIZE = 1000;

    protected $signature = 'instituta:prune-brain-stats {--dry-run : Count records eligible for pruning}';

    protected $description = 'Prune expired brain calls and daily usage totals';

    public function handle(): int
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        // A call waits for the rollup, however late. Calls without an organisation have no totals.
        $calls = ContractCall::query()->where('called_at', '<', $today->subMonthsNoOverflow(self::CALL_RETENTION_MONTHS))
            ->where(fn ($counted) => $counted->whereNull('organisation_id')->orWhere(
                fn ($rolledUp) => $rolledUp->whereNotNull('rolled_up_at')->where(
                    fn ($response) => $response->whereNull('response_token_estimate')->orWhereNotNull('response_repeated_items'),
                ),
            ));
        $firstKeptDay = BrainUsageTotalsService::firstKeptDay();
        $isDryRun = (bool) $this->option('dry-run');

        $deletedCalls = $isDryRun ? $calls->count() : 0;
        while (! $isDryRun && ($ids = (clone $calls)->orderBy('called_at')->limit(self::BATCH_SIZE)->pluck('id'))->isNotEmpty()) {
            $deletedCalls += ContractCall::query()->whereKey($ids)->delete();
        }

        $deletedTotals = 0;
        foreach (['brain_call_days', 'brain_item_days', 'brain_response_days'] as $table) {
            $expired = DB::table($table)->where('day', '<', $firstKeptDay);
            if ($isDryRun) {
                $deletedTotals += $expired->count();

                continue;
            }

            // One day is one small batch. The composite keys have no single ID to chunk by.
            while (($day = (clone $expired)->min('day')) !== null) {
                $deletedTotals += DB::table($table)->where('day', $day)->delete();
            }
        }

        $this->info(($isDryRun ? 'Would prune' : 'Pruned')." {$deletedCalls} brain calls and {$deletedTotals} daily totals.");

        return self::SUCCESS;
    }
}
