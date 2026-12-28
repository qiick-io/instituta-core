<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\LinkReplacedOAuthGrantsAction;
use App\Actions\PreserveLegacyMcpOAuthOptOutsAction;
use App\Actions\ReconcileNativeSourcesAction;
use App\Actions\ReindexNativeSectionAnchorsAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Models\Setting;
use App\Services\ActivityRetentionService;
use App\Services\PrincipalLifecycleService;
use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Post-fetch upgrade steps for a self-hosted Instituta install.
 *
 * The clear-first cache workflow is copied from qiick-io/app-ui
 * `standards/php/upgrade/` (F35): it never rebuilds config, route, event or view
 * caches — the deploy pipeline owns `optimize` / `config:cache`.
 */
#[AsCommand(name: 'instituta:upgrade')]
class UpgradeCommand extends Command
{
    use EnsuresFreshConfigurationForUpgradeTrait;

    protected $signature = 'instituta:upgrade
        {--force : Allow production APP_ENV}
        {--no-migrate : Skip php artisan migrate --force}
        {--no-permissions : Skip instituta:sync-permissions}
        {--prune-permissions : Pass --prune to instituta:sync-permissions}';

    protected $description = 'Run post-fetch upgrade steps (migrate, permissions sync, queue restart). Never use create-project to update.';

    private const int SCHEMA_DRIFT_EXIT_CODE = 3;

    private const int INCOMPLETE_APP_REVOCATION_EXIT_CODE = 4;

    /** The fresh worker never relays its output, so it hands the audit reviews to the parent in this file. */
    private const string AUDIT_REVIEWS_PATH = 'framework/instituta-upgrade-audit-reviews.json';

    private const string OUTBOUND_LEGACY_ENCRYPTION = 'outbound.encryption.should_accept_legacy';

    private const array PACKAGE_CHECKS = [
        'access:check' => 'Access',
        'ai-conversations:check' => 'AI conversation',
        'api-keys:check' => 'API keys',
        'audit:check' => 'Audit',
        'http-basics:check' => 'HTTP basics',
        'mcp-oauth:check' => 'MCP OAuth',
    ];

    /**
     * Artisan name of this upgrade command, used by the fresh-process retry.
     */
    protected function upgradeCommandName(): string
    {
        return 'instituta:upgrade';
    }

    /**
     * Boolean options forwarded to the fresh upgrade worker.
     *
     * @return list<string>
     */
    protected function upgradeRerunOptionNames(): array
    {
        return ['force', 'no-migrate', 'no-permissions', 'prune-permissions'];
    }

    public function handle(): int
    {
        if (! UpgradeCacheWorkflow::isCacheWorker()) {
            File::delete(storage_path(self::AUDIT_REVIEWS_PATH));
        }

        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            $this->reportUpgradeFailure($exitCode);
            $this->reportAuditReviewsOfFreshWorker($exitCode);

            return $exitCode;
        }

        $force = (bool) $this->option('force');

        if (app()->environment('production') && ! $force) {
            $this->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        if (config(self::OUTBOUND_LEGACY_ENCRYPTION) === true) {
            $this->error('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION before running this upgrade. See UPGRADING.md.');

            return self::FAILURE;
        }

        $this->warn('instituta:upgrade does not run composer or npm. Pull/fetch code first, then upgrade.');

        // Before the first migration, so that a failure here leaves the database as it was.
        // The boot has already refused an unusable AUDIT_CHAIN_KEY and, in production, ACTIVITYLOG_*.
        try {
            $this->assertAuditEnvironment();
        } catch (Throwable $exception) {
            $this->error('No migration was applied. '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('no-migrate')) {
            $this->info('Running migrate --force…');
            $code = $this->call('migrate', ['--force' => true]);

            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        if ($this->callSilently('instituta:check') !== self::SUCCESS) {
            $this->reportUpgradeFailure(self::SCHEMA_DRIFT_EXIT_CODE);

            return self::SCHEMA_DRIFT_EXIT_CODE;
        }

        $legacyVariables = LegacyMcpOAuthEnvironmentService::presentVariables();

        if ($legacyVariables !== []) {
            app(PreserveLegacyMcpOAuthOptOutsAction::class)->execute(LegacyMcpOAuthEnvironmentService::optOuts());
            $this->info('Legacy MCP OAuth opt-outs are preserved in Settings. Remove '.implode(', ', $legacyVariables).' before booting the application.');
        }

        app(ResetLegacySourceSharingAction::class)->execute();
        app(ReconcileNativeSourcesAction::class)->execute();
        app(ReindexNativeSectionAnchorsAction::class)->execute();

        $isInactiveAccountCleanupComplete = app(PrincipalLifecycleService::class)->revokeCredentialsForInactiveUsers();

        $linkedGrants = app(LinkReplacedOAuthGrantsAction::class)->execute();
        if ($linkedGrants > 0) {
            $this->info("Linked {$linkedGrants} replaced app connections to the ones that took over. Their open proposals can be approved again.");
        }

        if (! $this->option('no-permissions')) {
            $this->info('Running instituta:sync-permissions…');
            $args = [];

            if ($this->option('prune-permissions')) {
                $args['--prune'] = true;
            }

            $code = $this->call('instituta:sync-permissions', $args);

            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $this->info('Clearing caches…');
        // The default cache can share storage with the maintenance driver even under a different store name.
        $clearOptions = config('app.maintenance.driver') === 'cache' && app()->isDownForMaintenance()
            ? ['--except' => 'cache:clear']
            : [];
        $this->call('optimize:clear', $clearOptions);

        foreach (self::PACKAGE_CHECKS as $command => $package) {
            if ($this->callSilently($command) !== self::SUCCESS) {
                $this->error("{$package} validation failed. Run php artisan {$command} for details.");

                return self::FAILURE;
            }
        }

        if ($this->verifyAuditChains() !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (DB::getDriverName() === 'mysql' && $this->call('instituta:index-mysql-keywords') !== self::SUCCESS) {
            return self::FAILURE;
        }

        // Let operators retry an incomplete cleanup before committing the one-way Outbound cutover.
        if ($isInactiveAccountCleanupComplete) {
            $code = $this->upgradeOutboundEncryption();
            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $this->call('queue:restart');

        if (! $isInactiveAccountCleanupComplete) {
            $this->reportUpgradeFailure(self::INCOMPLETE_APP_REVOCATION_EXIT_CODE);

            return self::INCOMPLETE_APP_REVOCATION_EXIT_CODE;
        }

        $this->info('Automated subset done. The deploy pipeline rebuilds the configuration cache.');

        return self::SUCCESS;
    }

    /** Writes the one-time marker and converted rows together, only after strict Outbound validation passes. */
    private function upgradeOutboundEncryption(): int
    {
        $marker = [
            'scope' => SettingsRepositoryService::SCOPE_INSTANCE,
            'scope_id' => SettingsRepositoryService::SCOPE_ID_INSTANCE,
            'group' => 'upgrades',
            'key' => SettingsRepositoryService::OUTBOUND_ENCRYPTION_UPGRADED,
        ];

        if (Setting::query()->useWritePdo()->where($marker)->exists()) {
            return $this->checkOutbound();
        }

        $connection = DB::connection();
        $transactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // The unique setting serializes concurrent upgrades before either can rewrite rows.
            if (Setting::query()->createOrFirst($marker, ['value' => true])->wasRecentlyCreated) {
                $this->info('Running outbound:reencrypt…');
                config([self::OUTBOUND_LEGACY_ENCRYPTION => true]);

                try {
                    $code = $this->call('outbound:reencrypt');
                } finally {
                    config([self::OUTBOUND_LEGACY_ENCRYPTION => false]);
                }

                if ($code !== self::SUCCESS) {
                    return $code;
                }
            }

            $code = $this->checkOutbound();
            if ($code === self::SUCCESS) {
                $connection->commit();
            }

            return $code;
        } finally {
            if ($connection->transactionLevel() > $transactionLevel) {
                $connection->rollBack($transactionLevel);
            }
        }
    }

    /**
     * Fails on a break. Historical gaps that no retention receipt explains are listed under `reviews`: the upgrade
     * is complete, but a person must attribute and review them before the chain verifies and its purge resumes.
     */
    private function verifyAuditChains(): int
    {
        // Run directly with an OutputStyle of its own: Artisan::call() would replace the output callers read with
        // Artisan::output(), and a test's mocked console output would swallow the report.
        $buffer = new BufferedOutput;
        if ($this->resolveCommand('audit:verify')->run(new ArrayInput(['--json' => true]), new OutputStyle(new ArrayInput([]), $buffer)) === self::SUCCESS) {
            return self::SUCCESS;
        }

        $report = json_decode(trim($buffer->fetch()), true);

        if (! is_array($report) || ($report['breaks'] ?? null) !== [] || ! is_array($report['reviews'] ?? null) || $report['reviews'] === []) {
            $this->error('Audit verification failed. Run php artisan audit:verify for details.');

            return self::FAILURE;
        }

        if (UpgradeCacheWorkflow::isCacheWorker()) {
            File::put(storage_path(self::AUDIT_REVIEWS_PATH), json_encode($report['reviews'], JSON_THROW_ON_ERROR));
        }
        $this->printAuditReviewStep($report['reviews']);

        return self::SUCCESS;
    }

    /** Prints the reviews the fresh worker found, which its unrelayed output would otherwise drop. */
    private function reportAuditReviewsOfFreshWorker(int $exitCode): void
    {
        $path = storage_path(self::AUDIT_REVIEWS_PATH);
        if ($exitCode !== self::SUCCESS || UpgradeCacheWorkflow::isCacheWorker() || ! File::exists($path)) {
            return;
        }

        $reviews = json_decode(File::get($path), true);
        File::delete($path);

        if (is_array($reviews) && $reviews !== []) {
            $this->printAuditReviewStep($reviews);
        } else {
            $this->warn('Upgrade complete, with one manual step: the audit chains have historical gaps awaiting attribution and review. Run php artisan audit:verify --json and see docs/upgrade.md.');
        }
    }

    /** @param  array<array-key, mixed>  $reviews  the `reviews` of `audit:verify --json`, keyed by chain */
    private function printAuditReviewStep(array $reviews): void
    {
        $this->warn('Upgrade complete, with one manual step: these audit chains have historical gaps awaiting attribution and review.');
        foreach ($reviews as $gaps) {
            foreach ((array) $gaps as $gap) {
                $chain = $gap['organisation_id'] ?? 'instance';
                $this->line("  chain {$chain}: seal positions {$gap['first_position']}-{$gap['last_position']}");
            }
        }
        $this->line('Attribute each range with the backups, exports or purge records from before the upgrade. Then record the review once per chain from trusted maintenance code. $reviewer is the stored user who did the review. Write the reason between the quotes: the package refuses an empty one.');
        foreach ($reviews as $gaps) {
            $gaps = array_values((array) $gaps);
            $organisationId = ($gaps[0]['organisation_id'] ?? null) === null ? 'null' : var_export($gaps[0]['organisation_id'], true);
            $this->line("  Audit::acknowledgeHistoricalGaps({$organisationId}, [".implode(', ', array_column($gaps, 'first_position'))."], '', \$reviewer);");
        }
        $this->line('Afterwards run php artisan audit:verify --json, which must pass. Until then the purge skips these chains. See docs/upgrade.md.');
    }

    private function checkOutbound(): int
    {
        if ($this->callSilently('outbound:check') !== self::SUCCESS) {
            $this->error('Outbound validation failed. Run php artisan outbound:check for details. See UPGRADING.md.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function assertAuditEnvironment(): void
    {
        // Also the previous keys: pending erasures are encrypted with APP_KEY, even beside a dedicated audit key.
        Crypt::encryptString('preflight');

        // The migrations may still have to complete the table. audit:check covers it afterwards.
        $readiness = Audit::readiness();

        foreach ($readiness->codes as $index => $code) {
            if (! $code->isSchemaProblem()) {
                throw new RuntimeException($readiness->problems[$index]);
            }
        }

        if (Schema::hasTable('activity_log')) {
            app(ActivityRetentionService::class)->assertRoomForSeal();
        }
    }

    /** Report known failures in either process without relaying the worker's output. */
    private function reportUpgradeFailure(int $exitCode): void
    {
        if ($exitCode === self::SCHEMA_DRIFT_EXIT_CODE) {
            $this->error(CheckCommand::SCHEMA_DRIFT_HINT.'. Run php artisan instituta:check for details.');
        } elseif ($exitCode === self::INCOMPLETE_APP_REVOCATION_EXIT_CODE) {
            $this->error('Connected app revocation for inactive accounts is incomplete. Run this upgrade again to finish.');
        }
    }
}
