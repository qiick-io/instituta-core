<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PreserveLegacyMcpOAuthOptOutsAction;
use App\Actions\ReconcileNativeSourcesAction;
use App\Actions\ReindexNativeSectionAnchorsAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Services\ActivityRetentionService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Audit\Services\ActivityHashService;
use Qiick\Audit\Services\RetentionPurgeService;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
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

    private const int PREFLIGHT_LOCK_SECONDS = 10;

    private const array PACKAGE_CHECKS = [
        'access:check' => 'Access',
        'ai-conversations:check' => 'AI conversation',
        'api-keys:check' => 'API keys',
        'audit:check' => 'Audit',
        'http-basics:check' => 'HTTP basics',
        'outbound:check' => 'Outbound',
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
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            $this->reportSchemaDrift($exitCode);

            return $exitCode;
        }

        $force = (bool) $this->option('force');

        if (app()->environment('production') && ! $force) {
            $this->error('Refusing to run in production without --force.');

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
            $this->reportSchemaDrift(self::SCHEMA_DRIFT_EXIT_CODE);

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
        $this->call('optimize:clear');

        foreach (self::PACKAGE_CHECKS as $command => $package) {
            if ($this->callSilently($command) !== self::SUCCESS) {
                $this->error("{$package} validation failed. Run php artisan {$command} for details.");

                return self::FAILURE;
            }
        }

        if (DB::getDriverName() === 'mysql' && $this->call('instituta:index-mysql-keywords') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->call('queue:restart');
        $this->info('Automated subset done. The deploy pipeline rebuilds the configuration cache.');

        return self::SUCCESS;
    }

    /**
     * shortcut: uses two internal classes of laravel-audit, because audit:check also needs the
     * migrated table. Replace them when a release has a public check without it (rc.7).
     */
    private function assertAuditEnvironment(): void
    {
        // Also the previous keys: pending erasures are encrypted with APP_KEY, even beside a dedicated audit key.
        Crypt::encryptString('preflight');
        ActivityHashService::fromConfig(config());
        $lock = RetentionPurgeService::retentionLock('instituta:upgrade-preflight:'.Str::uuid(), self::PREFLIGHT_LOCK_SECONDS);

        if (! $lock->get() || ! $lock->release()) {
            throw new RuntimeException('The cache store (CACHE_STORE) could not take and release a lock.');
        }

        if (Schema::hasTable('activity_log')) {
            app(ActivityRetentionService::class)->assertRoomForFirstSeal();
        }
    }

    /** Report schema drift in either process while preserving the cache worker's silent output contract. */
    private function reportSchemaDrift(int $exitCode): void
    {
        if ($exitCode === self::SCHEMA_DRIFT_EXIT_CODE) {
            $this->error(CheckCommand::SCHEMA_DRIFT_HINT.'. Run php artisan instituta:check for details.');
        }
    }
}
