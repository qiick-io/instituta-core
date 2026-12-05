<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Validates Instituta deploy-time resources on the write connection.
 *
 * Proves the brain perimeter candidate views exist so a beta database that
 * missed the folded create migration fails closed with the reset path instead
 * of SQL errors on every brain read.
 */
#[AsCommand(name: 'instituta:check')]
class CheckCommand extends Command
{
    protected $signature = 'instituta:check';

    protected $description = 'Check Instituta schema resources required for brain authorization';

    private const string RESET_HINT = 'Beta databases must reset: php artisan migrate:fresh --drop-views --seed, then php artisan instituta:setup-link.';

    public function handle(BrainResourceRegistryService $resources): int
    {
        $problems = [];

        foreach (['brain_perimeter_records', 'brain_perimeter_product_scope'] as $view) {
            if (! $this->viewExists($view)) {
                $problems[] = "View [{$view}] is missing. ".self::RESET_HINT;
            }
        }

        foreach ($resources->candidateTables() as $recordType => $view) {
            if (! $this->viewExists($view)) {
                $problems[] = "Candidate view [{$view}] for record type [{$recordType}] is missing (typed perimeter reads need every brain_*_candidates view). ".self::RESET_HINT;
            }
        }

        if ($problems === []) {
            $this->info('Instituta brain perimeter views are ready.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error(OutputFormatter::escape($problem));
        }

        return self::FAILURE;
    }

    /**
     * Schema::hasTable ignores views on MySQL; column listing matches access:check.
     */
    private function viewExists(string $view): bool
    {
        return Schema::getColumns($view) !== [];
    }
}
