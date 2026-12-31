<?php

declare(strict_types=1);

use App\Actions\ResetLegacySourceSharingAction;
use App\Models\Setting;
use App\Models\Source;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * F35: upgrade survives a build-time config cache without ever rebuilding it.
 * Child Artisan calls stay fake; no test touches a real database or process.
 */
function temporaryCachedConfigurationPath(): string
{
    return sys_get_temp_dir().'/instituta-upgrade-'.bin2hex(random_bytes(6)).'-config.php';
}

/**
 * @param  array<string, string>  $environment
 * @return array<string, string|false>
 */
function withUpgradeEnvironment(array $environment): array
{
    $previous = [];

    foreach ($environment as $name => $value) {
        $previous[$name] = $_ENV[$name] ?? getenv($name) ?: false;
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }

    return $previous;
}

/**
 * @param  array<string, string|false>  $previous
 */
function restoreUpgradeEnvironment(array $previous): void
{
    foreach ($previous as $name => $value) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);

        if ($value !== false && $value !== '') {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
    }
}

/**
 * @return callable(PendingProcess): bool
 */
function ranConfigClear(): callable
{
    return fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'config:clear');
}

/**
 * @return callable(PendingProcess): bool
 */
function ranAuditVerify(): callable
{
    return fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'audit:verify');
}

/** What `audit:verify --json` prints. */
function verifyReport(array $breaks = [], array $reviews = [], array $initialisations = []): string
{
    return json_encode(['verified' => 2, 'gaps' => 0, 'historical_gaps' => count($reviews), 'breaks' => (object) $breaks, 'reviews' => (object) $reviews, 'initialisations' => (object) $initialisations, 'starts' => (object) [], 'warnings' => []], JSON_THROW_ON_ERROR);
}

/**
 * Runs the upgrade from a cached configuration; the fresh worker succeeds and audit:verify answers $verify.
 *
 * @param  Closure(): FakeProcessResult  $verify
 */
function upgradeFromCachedConfiguration(Closure $verify, ?Closure $worker = null): PendingCommand
{
    $cachedConfigurationPath = temporaryCachedConfigurationPath();
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment(['APP_CONFIG_CACHE' => $cachedConfigurationPath]);
    test()->beforeApplicationDestroyed(static function () use ($previous, $cachedConfigurationPath): void {
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
    });
    app()->instance('config_loaded_from_cache', true);
    Process::fake(fn (PendingProcess $process): FakeProcessResult => match (true) {
        ranAuditVerify()($process) => $verify(),
        str_contains(implode(' ', (array) $process->command), 'instituta:upgrade') => $worker === null ? Process::result('Internal worker output') : $worker(),
        default => Process::result(),
    });

    return test()->artisan('instituta:upgrade', ['--no-migrate' => true]);
}

function timedOut(): ProcessTimedOutException
{
    return new ProcessTimedOutException(new SymfonyProcessTimedOutException(new SymfonyProcess(['php', 'artisan']), SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
}

/** A real child that a signal ended, as an operator's SIGTERM would. */
function signaled(): ProcessSignaledException
{
    try {
        (new SymfonyProcess(['sh', '-c', 'kill -TERM $$']))->run();
    } catch (ProcessSignaledException $exception) {
        return $exception;
    }

    throw new LogicException('The child was not signaled.');
}

beforeEach(fn () => useSharedLockStore());

it('boots the follow-up audit:verify from the files of the target environment, never from a configuration cache', function (): void {
    $previous = withUpgradeEnvironment(['APP_ENV' => 'staging']);

    try {
        upgradeFromCachedConfiguration(fn () => Process::result(verifyReport()))->assertSuccessful();
    } finally {
        restoreUpgradeEnvironment($previous);
    }

    Process::assertRan(fn (PendingProcess $process): bool => ranAuditVerify()($process)
        && ($process->environment['APP_ENV'] ?? null) === 'staging'
        && in_array('--env=staging', (array) $process->command, true)
        && is_string($process->environment['APP_CONFIG_CACHE'] ?? null)
        && ! file_exists($process->environment['APP_CONFIG_CACHE']));
});

it('fails when audit:verify lists reviews but ends with an unexpected status', function (): void {
    $reviews = ['instance' => [['organisation_id' => null, 'first_position' => 1, 'last_position' => 3, 'predates_retention_floors' => true]]];

    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(reviews: $reviews), exitCode: 255))
        ->expectsOutputToContain('Run php artisan audit:verify --json yourself')
        ->doesntExpectOutputToContain('Upgrade complete, with one manual step')
        ->assertFailed();
});

it('gives the recovery steps of the stage that a signal stopped', function (bool $isWorkerSignaled, string $message): void {
    upgradeFromCachedConfiguration(
        fn () => $isWorkerSignaled ? Process::result(verifyReport()) : throw signaled(),
        $isWorkerSignaled ? fn () => throw signaled() : null,
    )
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'the fresh worker' => [true, 'The fresh upgrade process was stopped by a signal'],
    'the follow-up audit:verify' => [false, 'audit:verify was stopped by a signal'],
]);

it('prints the review step of a fresh audit:verify after the fresh worker', function (): void {
    $reviews = ['instance' => [['organisation_id' => null, 'first_position' => 1, 'last_position' => 3, 'predates_retention_floors' => true]]];

    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(reviews: $reviews), exitCode: 1))
        ->expectsOutputToContain('historical gaps awaiting attribution and review')
        ->expectsOutputToContain('chain instance: seal positions 1-3')
        ->expectsOutputToContain("Audit::acknowledgeHistoricalGaps(null, [1], '', \$reviewer);")
        ->doesntExpectOutputToContain('Internal worker output')
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process): bool => ranAuditVerify()($process) && $process->timeout >= 600);
});

it('prints the acknowledgement step of chain initialisations awaiting review', function (): void {
    $initialisations = [
        'instance' => [['organisation_id' => null, 'sequence' => 4, 'created_at' => '2026-12-31 10:00:00', 'is_acknowledged' => false]],
        'org' => [['organisation_id' => '01a2a20e-bab3-7f68-8bb0-7e7c724b43b2', 'sequence' => 2, 'created_at' => '2026-12-31 10:00:00', 'is_acknowledged' => true]],
    ];

    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(initialisations: $initialisations), exitCode: 2))
        ->expectsOutputToContain('audit chain initialisations await review')
        ->expectsOutputToContain('chain instance: initialisation 4 recorded 2026-12-31 10:00:00')
        ->expectsOutputToContain("Audit::acknowledgeChainInitialisation(null, 4, '', \$reviewer);")
        ->doesntExpectOutputToContain('acknowledgeChainInitialisation(\'01a2a20e')
        ->assertSuccessful();
});

it('prints the completion banner once when gaps and initialisations both await review', function (): void {
    $reviews = ['instance' => [['organisation_id' => null, 'first_position' => 1, 'last_position' => 3, 'predates_retention_floors' => true]]];
    $initialisations = ['instance' => [['organisation_id' => null, 'sequence' => 4, 'created_at' => '2026-12-31 10:00:00', 'is_acknowledged' => false]]];

    $command = upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(reviews: $reviews, initialisations: $initialisations), exitCode: 1))
        ->expectsOutputToContain('historical gaps awaiting attribution and review')
        ->expectsOutputToContain('In the same step, these audit chain initialisations await review.')
        ->doesntExpectOutput('Upgrade complete, with one manual step: these audit chain initialisations await review.');
    $command->assertSuccessful();
});

it('fails when audit:verify exits 2 without a pending initialisation', function (): void {
    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(), exitCode: 2))
        ->expectsOutputToContain('Run php artisan audit:verify --json yourself')
        ->doesntExpectOutputToContain('Upgrade complete, with one manual step')
        ->assertFailed();
});

it('fails after the fresh worker when audit:verify reports a break', function (): void {
    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport(breaks: ['instance' => 'row 7 changed']), exitCode: 1))
        ->expectsOutputToContain('chain instance: row 7 changed')
        ->expectsOutputToContain('The audit log does not verify')
        ->doesntExpectOutputToContain('Upgrade complete, with one manual step')
        ->assertFailed();
});

it('fails with a diagnostic when audit:verify after the fresh worker gives no report', function (Closure $verify): void {
    upgradeFromCachedConfiguration($verify)
        ->expectsOutputToContain('Run php artisan audit:verify --json yourself')
        ->assertFailed();
})->with([
    'unreadable output' => [fn () => Process::result('PHP Fatal error', exitCode: 255)],
    'timeout' => [fn () => throw timedOut()],
]);

it('stops with an actionable message when the fresh worker times out', function (): void {
    upgradeFromCachedConfiguration(fn () => Process::result(verifyReport()), fn () => throw timedOut())
        ->expectsOutputToContain('did not finish in time')
        ->assertFailed();

    Process::assertNotRan(ranAuditVerify());
});

it('clears a stale config cache and re-runs upgrade in a fresh process before migrating', function (): void {
    $cachedConfigurationPath = temporaryCachedConfigurationPath();
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment(['APP_CONFIG_CACHE' => $cachedConfigurationPath]);
    $this->app->instance('config_loaded_from_cache', true);
    Process::fake(fn (PendingProcess $process): FakeProcessResult => ranAuditVerify()($process) ? Process::result(verifyReport()) : Process::result());

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('cleared it and continuing in a fresh process.')
            ->assertSuccessful();
    } finally {
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
    }

    expect(File::exists($cachedConfigurationPath))->toBeFalse()
        ->and(Cache::get('illuminate:queue:restart'))->toBeNull();

    Process::assertRan(ranConfigClear());
    Process::assertRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'instituta:upgrade')
        && str_contains(implode(' ', (array) $process->command), '--no-migrate'));
});

it('reports a known failure from the fresh upgrade worker', function (int $exitCode, string $message): void {
    $cachedConfigurationPath = temporaryCachedConfigurationPath();
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment(['APP_CONFIG_CACHE' => $cachedConfigurationPath]);
    $this->app->instance('config_loaded_from_cache', true);
    Process::fake(fn (PendingProcess $process): FakeProcessResult => ranConfigClear()($process)
        ? Process::result()
        : Process::result(output: 'Internal worker output', exitCode: $exitCode));

    try {
        $this->artisan('instituta:upgrade')
            ->expectsOutputToContain($message)
            ->doesntExpectOutputToContain('Internal worker output')
            ->assertExitCode($exitCode);
    } finally {
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
    }
})->with([
    'beta schema drift' => [3, 'beta schema drift: reset the database (docs/upgrade.md)'],
    'incomplete app revocation' => [4, 'Connected app revocation for inactive accounts is incomplete. Run this upgrade again to finish.'],
]);

it('runs the upgrade steps and queue:restart in a fresh worker without rebuilding config', function (): void {
    $previous = withUpgradeEnvironment([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1']);
    Process::fake();

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('Automated subset done.')
            ->assertSuccessful();
    } finally {
        restoreUpgradeEnvironment($previous);
    }

    expect(Cache::get('illuminate:queue:restart'))->not->toBeNull();

    Process::assertRan(ranConfigClear());
    Process::assertNotRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'artisan instituta:upgrade'));
    Process::assertNotRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'config:cache'));
});

it('stops before restarting workers when the AI conversation check fails', function (): void {
    Process::fake();
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'ai-conversations:check';

        public function handle(): int
        {
            return self::FAILURE;
        }
    });

    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Run php artisan ai-conversations:check for details.')
        ->assertFailed();

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('keeps cache-backed maintenance active until the deployment takes the app up', function (): void {
    Process::fake();
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'database']);
    $this->artisan('down')->assertSuccessful();
    $maintenancePayload = $this->app->maintenanceMode()->data();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();

    expect($this->app->isDownForMaintenance())->toBeTrue()
        ->and($this->app->maintenanceMode()->data())->toBe($maintenancePayload);

    $this->artisan('up')->assertSuccessful();

    expect($this->app->isDownForMaintenance())->toBeFalse();
});

it('forwards the process APP_ENV target to config:clear', function (): void {
    $previous = withUpgradeEnvironment([
        UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1',
        'APP_ENV' => 'staging',
    ]);
    Process::fake();

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();
    } finally {
        restoreUpgradeEnvironment($previous);
    }

    Process::assertRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), 'config:clear')
        && str_contains(implode(' ', (array) $process->command), '--env=staging'));
});

it('runs migrations and permission pruning after the cache check', function (): void {
    Process::fake();

    $this->artisan('instituta:upgrade', ['--prune-permissions' => true])
        ->expectsOutputToContain('Running migrate --force…')
        ->expectsOutputToContain('Running instituta:sync-permissions…')
        ->assertSuccessful();
});

it('still refuses production without --force after the cache check', function (): void {
    app()->instance('env', 'production');
    Process::fake();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('Refusing to run in production without --force.')
        ->assertFailed();
});

it('warns when the process target disagrees with a cached environment', function (): void {
    $cachedConfigurationPath = temporaryCachedConfigurationPath();
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment([
        'APP_CONFIG_CACHE' => $cachedConfigurationPath,
        'APP_ENV' => 'production',
    ]);
    $this->app->instance('config_loaded_from_cache', true);
    Process::fake(fn (PendingProcess $process): FakeProcessResult => ranAuditVerify()($process) ? Process::result(verifyReport()) : Process::result());

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('disagrees with the cached configuration (testing)')
            ->assertSuccessful();
    } finally {
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), '--env=production'));
});

it('refuses to migrate when the upgrade worker booted from a config cache', function (): void {
    $previous = withUpgradeEnvironment([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1']);
    $this->app->instance('config_loaded_from_cache', true);
    Process::fake();

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('Refusing to migrate')
            ->assertFailed();
    } finally {
        restoreUpgradeEnvironment($previous);
    }

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();
    Process::assertNothingRan();
});

it('stops when clearing the configuration cache fails', function (): void {
    $previous = withUpgradeEnvironment([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1']);
    Process::fake(fn (): FakeProcessResult => Process::result('', '', 1));

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('config:clear failed while preparing a fresh upgrade configuration.')
            ->assertFailed();
    } finally {
        restoreUpgradeEnvironment($previous);
    }

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('stops when a cached configuration is loaded after clearing', function (): void {
    $previous = withUpgradeEnvironment([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1']);
    Process::fake(function (): FakeProcessResult {
        app()->instance('config_loaded_from_cache', true);

        return Process::result();
    });

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('This upgrade process still has a cached configuration loaded')
            ->assertFailed();
    } finally {
        restoreUpgradeEnvironment($previous);
    }
});

it('stops when the cache file cannot be removed', function (): void {
    $directory = sys_get_temp_dir().'/instituta-upgrade-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $cachedConfigurationPath = $directory.'/config.php';
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment([
        UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1',
        'APP_CONFIG_CACHE' => $cachedConfigurationPath,
    ]);
    chmod($directory, 0500);
    Process::fake();

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('Could not remove the configuration cache at')
            ->assertFailed();
    } finally {
        chmod($directory, 0700);
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
        rmdir($directory);
    }
});

it('stops when a config cache reappears before migrate', function (): void {
    $cachedConfigurationPath = temporaryCachedConfigurationPath();
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    $previous = withUpgradeEnvironment([
        UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1',
        'APP_CONFIG_CACHE' => $cachedConfigurationPath,
    ]);
    Process::fake(function () use ($cachedConfigurationPath): FakeProcessResult {
        File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");

        return Process::result();
    });

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('configuration cache is still present')
            ->assertFailed();
    } finally {
        restoreUpgradeEnvironment($previous);
        File::delete($cachedConfigurationPath);
    }

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('clears beta source sharing once before enabling cross-company reads', function (): void {
    Process::fake();
    Setting::query()->where(ResetLegacySourceSharingAction::marker())->delete();
    $legacy = Source::factory()->shared()->create();
    $other = Source::factory()->shared()->create();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();
    expect($legacy->refresh()->is_shared)->toBeFalse()
        ->and($other->refresh()->is_shared)->toBeFalse();

    $legacy->update(['is_shared' => true]);
    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();
    expect($legacy->refresh()->is_shared)->toBeTrue();
});
