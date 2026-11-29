<?php

declare(strict_types=1);

use App\Services\Upgrade\ConfigurationCache;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

it('resolves the target from CLI --env first and then the process APP_ENV', function (): void {
    expect(UpgradeCacheWorkflow::targetEnvironment('staging', 'production'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, 'staging'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment('', ''))->toBeNull()
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, null))->toBeNull();
});

it('reads APP_ENV only from the process environment', function (): void {
    expect(UpgradeCacheWorkflow::processAppEnvironment(['APP_ENV' => 'staging']))->toBe('staging')
        ->and(UpgradeCacheWorkflow::processAppEnvironment(['APP_ENV' => '']))->toBeNull();
});

it('reads an explicit --env from console input without inventing one', function (): void {
    $definition = new InputDefinition([new InputOption('env', null, InputOption::VALUE_REQUIRED)]);
    $withEnvironment = new ArrayInput(['--env' => 'staging'], $definition);
    $withoutEnvironment = new ArrayInput([], $definition);

    $read = fn (ArrayInput $input): ?string => UpgradeCacheWorkflow::explicitCliEnvironment(
        fn (string $option, bool $onlyParams): bool => $input->hasParameterOption($option, $onlyParams),
        fn (string $option, mixed $default, bool $onlyParams): mixed => $input->getParameterOption($option, $default, $onlyParams),
    );

    expect($read($withEnvironment))->toBe('staging')
        ->and($read($withoutEnvironment))->toBeNull();
});

it('refuses to treat a cached environment name as the upgrade target', function (): void {
    expect(UpgradeCacheWorkflow::environmentDisagrees('staging', 'production'))->toBeTrue()
        ->and(UpgradeCacheWorkflow::environmentDisagrees('staging', null))->toBeFalse()
        ->and(UpgradeCacheWorkflow::environmentDisagrees(null, 'production'))->toBeFalse();
});

it('builds fresh-process commands with only the requested options', function (): void {
    expect(UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'instituta:upgrade',
        ['force', 'no-migrate', 'prune-permissions'],
        fn (string $option): bool => $option === 'force' || $option === 'prune-permissions',
        'staging',
    ))->toBe([
        '/usr/bin/php', 'artisan', 'instituta:upgrade', '--no-interaction',
        '--env=staging', '--force', '--prune-permissions',
    ]);

    expect(UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'instituta:upgrade',
        [],
        fn (string $option): bool => false,
        null,
    ))->toBe(['/usr/bin/php', 'artisan', 'instituta:upgrade', '--no-interaction']);
});

it('keeps the target stable and scrubs APP_ENV for children when no target was set', function (): void {
    $worker = UpgradeCacheWorkflow::workerEnvironment('staging', ['PATH' => '/usr/bin']);

    expect($worker['PATH'])->toBe('/usr/bin')
        ->and($worker['APP_ENV'])->toBe('staging')
        ->and($worker[UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE])->toBe('staging')
        ->and(UpgradeCacheWorkflow::isCacheWorker($worker))->toBeTrue();

    $scrubbed = UpgradeCacheWorkflow::workerEnvironment(null);
    $clearScrubbed = UpgradeCacheWorkflow::clearChildEnvironment(null);

    expect($scrubbed['APP_ENV'])->toBeFalse()
        ->and($scrubbed[UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE])->toBe('')
        ->and($clearScrubbed['APP_ENV'])->toBeFalse()
        ->and(UpgradeCacheWorkflow::clearChildEnvironment('staging'))->toBe([
            UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE => 'staging',
            'APP_ENV' => 'staging',
        ]);
});

it('recognises the worker marker from an environment array and from putenv', function (): void {
    expect(UpgradeCacheWorkflow::isCacheWorker([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1']))->toBeTrue()
        ->and(UpgradeCacheWorkflow::isCacheWorker([UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '0']))->toBeFalse();

    putenv(UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE.'=1');

    try {
        expect(UpgradeCacheWorkflow::isCacheWorker())->toBeTrue();
    } finally {
        putenv(UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE);
    }
});

it('preserves child exit codes and clears config without implying a rebuild', function (): void {
    expect(UpgradeCacheWorkflow::preserveExitCode(0))->toBe(0)
        ->and(UpgradeCacheWorkflow::preserveExitCode(42))->toBe(42)
        ->and(UpgradeCacheWorkflow::preserveExitCode(-1))->toBe(1)
        ->and(UpgradeCacheWorkflow::configClearCommand('/usr/bin/php', 'staging'))->toBe([
            '/usr/bin/php', 'artisan', 'config:clear', '--no-interaction', '--env=staging',
        ])
        ->and(UpgradeCacheWorkflow::configClearCommand('/usr/bin/php'))->toBe([
            '/usr/bin/php', 'artisan', 'config:clear', '--no-interaction',
        ]);
});

it('accepts clear-then-steps-then-queue-restart wiring and rejects a cache rebuild', function (): void {
    expect(UpgradeCacheWorkflow::validateHandleWiring(
        file_get_contents(base_path('app/Console/Commands/UpgradeCommand.php')),
    ))->toBe([]);

    $broken = <<<'PHP'
        $this->call('migrate');
        $this->beginUpgradeWithFreshConfiguration();
        $this->call('config:cache');
        $this->call('queue:restart');
    PHP;

    expect(UpgradeCacheWorkflow::validateHandleWiring($broken))->toContain(
        'handle() must not call migrate before beginUpgradeWithFreshConfiguration().',
        'handle() must not call config:cache; leave caching to the deploy pipeline.',
    );

    $cacheRebuild = <<<'PHP'
        $this->call('queue:restart');
        $this->call('migrate');
        $this->beginUpgradeWithFreshConfiguration();
        $this->finishUpgradeConfigurationCache();
        $this->call('config:cache');
        $this->call('route:cache');
        $this->call('optimize');
    PHP;

    expect(UpgradeCacheWorkflow::validateHandleWiring($cacheRebuild))->toContain(
        'handle() must call queue:restart after beginUpgradeWithFreshConfiguration().',
        'handle() must return the beginUpgradeWithFreshConfiguration() exit code when it is non-null.',
        'handle() must not call finishUpgradeConfigurationCache(); upgrade never rebuilds the config cache.',
        'handle() must not rebuild route/event/view caches; leave caching to the deploy pipeline.',
        'handle() must not call in-process optimize; leave caching to the deploy pipeline (optimize:clear is fine).',
    );
});

it('purges a stale configuration cache file', function (): void {
    $cachedConfigurationPath = sys_get_temp_dir().'/instituta-config-'.bin2hex(random_bytes(6)).'.php';
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'production']];\n");

    try {
        expect(ConfigurationCache::isAbsent($cachedConfigurationPath))->toBeFalse()
            ->and(ConfigurationCache::purge($cachedConfigurationPath))->toBeTrue()
            ->and(ConfigurationCache::isAbsent($cachedConfigurationPath))->toBeTrue()
            ->and(ConfigurationCache::purge($cachedConfigurationPath))->toBeTrue();
    } finally {
        File::delete($cachedConfigurationPath);
    }
});
