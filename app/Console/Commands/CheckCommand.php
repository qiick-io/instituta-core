<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterViewsService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\CreateMigrationSchemaService;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Validates the live app tables and brain perimeter views before deployment.
 */
#[AsCommand(name: 'instituta:check')]
class CheckCommand extends Command
{
    protected $signature = 'instituta:check';

    protected $description = 'Check Instituta tables, columns and brain perimeter views on the write connection';

    public const string SCHEMA_DRIFT_HINT = 'beta schema drift: reset the database (docs/upgrade.md)';

    private const string MARIADB_SEARCH_WARNING = 'MariaDB is not supported for search and context until after 1.0: it has no keyword search driver, so both answer search_unsupported. Lessons can be approved but do not arrive with the context. Use SQLite, PostgreSQL or MySQL (docs/installation.md).';

    private const string RESET_HINT = 'Beta databases must reset: php artisan migrate:fresh --drop-views --seed, then php artisan instituta:setup-link.';

    public function handle(BrainResourceRegistryService $resources, CreateMigrationSchemaService $schema, DatabaseManager $database, BrainPerimeterViewsService $views): int
    {
        if ($this->call('settings:check') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $connection = $database->connection();

        // isMaria() also recognises a MariaDB server behind the mysql driver.
        if ($connection instanceof MySqlConnection && $connection->isMaria()) {
            $this->warn(self::MARIADB_SEARCH_WARNING);
        }

        $schemaProblems = $schema->problems($database);

        if ($schemaProblems !== []) {
            foreach ($schemaProblems as $problem) {
                $this->error(OutputFormatter::escape($problem));
            }

            $this->error(self::SCHEMA_DRIFT_HINT);

            return self::FAILURE;
        }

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

        if ($problems === [] && $connection->getDriverName() === 'mysql') {
            $problems = $views->mysqlRecordKeyProblems($connection->getSchemaBuilder());

            if ($problems !== []) {
                $problems[] = self::SCHEMA_DRIFT_HINT;
            }
        }

        if ($problems === []) {
            $this->info('Instituta tables, columns and brain perimeter views are ready.');

            $fallbackOrganisations = VaultVersion::query()->useWritePdo()->whereNotNull('sync_source_id')
                ->distinct()->orderBy('organisation_id')->pluck('organisation_id');

            if ($fallbackOrganisations->isEmpty()) {
                $this->line('Published-vault fallback is inactive.');
            }

            foreach ($fallbackOrganisations as $organisationId) {
                $this->warn('Published-vault fallback is active for organisation ['.OutputFormatter::escape($organisationId).']. Unpinned contract reads across this organisation serve only published vault content.');
            }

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
