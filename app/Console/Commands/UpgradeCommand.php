<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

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
            return $exitCode;
        }

        $force = (bool) $this->option('force');

        if (app()->environment('production') && ! $force) {
            $this->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        $this->warn('instituta:upgrade does not run composer or npm. Pull/fetch code first, then upgrade.');

        if (! $this->option('no-migrate')) {
            $this->info('Running migrate --force…');
            $code = $this->call('migrate', ['--force' => true]);

            if ($code !== self::SUCCESS) {
                return $code;
            }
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
        $this->call('optimize:clear');

        if ($this->callSilently('access:check') !== self::SUCCESS) {
            $this->error('Access validation failed. Run php artisan access:check for details.');

            return self::FAILURE;
        }

        if ($this->callSilently('instituta:check') !== self::SUCCESS) {
            $this->error('Instituta validation failed. Run php artisan instituta:check for details.');

            return self::FAILURE;
        }

        if ($this->callSilently('ai-conversations:check') !== self::SUCCESS) {
            $this->error('AI conversation validation failed. Run php artisan ai-conversations:check for details.');

            return self::FAILURE;
        }

        $this->call('queue:restart');
        $this->info('Automated subset done. The deploy pipeline rebuilds the configuration cache.');

        return self::SUCCESS;
    }
}
