<?php

declare(strict_types=1);

use App\Actions\ReindexNativeSectionAnchorsAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Console\Commands\InstallCommand;
use App\Console\Commands\UpgradeCommand;
use App\Models\User;
use App\Services\InitialSuperAdminPasswordService;
use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use App\Services\Upgrade\UpgradeInstallationLockService;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use Qiick\Outbound\Models\WebhookEndpoint;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('protects the runtime-configured environment under every installer command spelling', function (string $commandName): void {
    $arguments = ['artisan', $commandName, '--force', '--no-npm', '--no-interaction'];

    File::partialMock()->shouldReceive('copy')->never();
    expect(app(InstallCommand::RUNTIME_CONFIGURATION_BINDING))->toBeTrue();

    $output = new BufferedOutput;
    $result = app(Kernel::class)->handle(new ArgvInput($arguments), $output);

    expect($result)->toBe(InstallCommand::FAILURE)
        ->and($output->fetch())->toContain('php artisan instituta:setup-link');
})->with(['instituta:install', 'instituta:instal', 'i:inst']);

it('protects the live environment even when the installer is forced', function (string $deployment): void {
    $envPath = base_path('.env');
    $previousContents = File::exists($envPath) ? File::get($envPath) : null;
    $previousEnvironment = $_SERVER['APP_ENV'] ?? null;
    $previousCloud = getenv('LARAVEL_CLOUD');

    try {
        app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);

        if ($deployment === 'production') {
            $_SERVER['APP_ENV'] = 'production';
        } elseif ($deployment === 'cloud') {
            putenv('LARAVEL_CLOUD=1');
        } else {
            app()->forgetInstance(InstallCommand::RUNTIME_CONFIGURATION_BINDING);
        }

        File::partialMock()->shouldReceive('copy')->never();

        $this->artisan('instituta:install', [
            '--force' => true,
            '--no-npm' => true,
            '--owner-password' => 'A-random-Password42!',
        ])
            ->expectsOutputToContain('php artisan instituta:setup-link')
            ->assertFailed();

        expect(File::exists($envPath) ? File::get($envPath) : null)->toBe($previousContents);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('organisations', 0);
    } finally {
        if ($previousEnvironment === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $previousEnvironment;
        }

        putenv($previousCloud === false ? 'LARAVEL_CLOUD' : 'LARAVEL_CLOUD='.$previousCloud);
    }
})->with(['production', 'cloud', 'missing runtime snapshot']);

it('writes app name url and minimal stack from instituta:install', function (): void {
    $envBackup = null;
    $envPath = base_path('.env');

    if (File::exists($envPath)) {
        $envBackup = File::get($envPath);
    }

    try {
        app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);
        $this->artisan('instituta:install', [
            '--force' => true,
            '--no-npm' => true,
            '--no-owner' => true,
            '--app-name' => 'Beta Brain',
            '--app-url' => 'https://instituta-core.test',
            '--stack' => 'minimal',
        ])->assertSuccessful();

        $env = File::get($envPath);

        expect($env)->toContain('APP_NAME=')
            ->and($env)->toMatch('/^APP_NAME=.*Beta Brain/m')
            ->and($env)->toContain('APP_URL=https://instituta-core.test')
            ->and($env)->toContain('QUEUE_CONNECTION=database')
            ->and($env)->toContain('CACHE_STORE=database');
    } finally {
        if ($envBackup === null) {
            File::delete($envPath);
        } else {
            File::put($envPath, $envBackup);
        }
    }
});

it('refuses an unknown install stack', function (): void {
    $this->artisan('instituta:install', [
        '--force' => true,
        '--no-npm' => true,
        '--no-owner' => true,
        '--stack' => 'sail',
    ])->assertFailed();
});

it('uses the shared fleet password check for the owner', function (): void {
    $envBackup = File::exists(base_path('.env')) ? File::get(base_path('.env')) : null;
    app()->instance(InitialSuperAdminPasswordService::class, new class extends InitialSuperAdminPasswordService
    {
        public function failureReason(?string $password, array $owner = []): ?string
        {
            return 'INITIAL_SUPER_ADMIN_PASSWORD is the default password.';
        }
    });

    try {
        $this->artisan('instituta:install', [
            '--force' => true,
            '--write-env' => true,
            '--no-npm' => true,
            '--owner-password' => 'PASSWORD',
        ])
            ->expectsOutputToContain('INITIAL_SUPER_ADMIN_PASSWORD is the default password.')
            ->assertFailed();

        expect(User::query()->exists())->toBeFalse();
    } finally {
        if ($envBackup === null) {
            File::delete(base_path('.env'));
        } else {
            File::put(base_path('.env'), $envBackup);
        }
    }
});

it('refuses a second concurrent upgrade on the same installation', function (): void {
    useSharedUpgradeInstallationStorage();
    Process::fake();

    $lock = new UpgradeInstallationLockService;
    expect($lock->acquire(UpgradeCommand::upgradeInstallationLockMaximumSeconds()))->toBeTrue();

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('Another upgrade is already running')
            ->assertFailed();
    } finally {
        $lock->release();
    }
});

it('refuses a second upgrade when the cache prefix differs from an in-flight run', function (): void {
    useSharedUpgradeInstallationStorage();
    Process::fake();

    config(['cache.prefix' => 'stale-config-prefix-']);
    $inFlight = new UpgradeInstallationLockService;
    expect($inFlight->acquire(UpgradeCommand::upgradeInstallationLockMaximumSeconds()))->toBeTrue();

    try {
        config(['cache.prefix' => 'fresh-files-prefix-']);

        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('Another upgrade is already running')
            ->assertFailed();
    } finally {
        $inFlight->release();
    }
});

it('acquires the installation flock before database cache tables exist', function (): void {
    config(['cache.default' => 'database']);

    Schema::dropIfExists('cache_locks');
    Schema::dropIfExists('cache');

    $lock = new UpgradeInstallationLockService;
    expect($lock->acquire(UpgradeCommand::upgradeInstallationLockMaximumSeconds()))->toBeTrue();
    $lock->release();
});

it('runs instituta:upgrade migrate permissions sync and cache clear without create-project', function (): void {
    useSharedLockStore();
    Process::fake();

    $packageManifest = $this->app->getCachedPackagesPath();
    $serviceManifest = $this->app->getCachedServicesPath();

    foreach ([$packageManifest, $serviceManifest] as $manifest) {
        expect(dirname($manifest))->not->toBe(base_path('bootstrap/cache'))
            ->and(is_file($manifest))->toBeTrue();
    }

    $this->artisan('instituta:upgrade', [
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('does not run composer or npm')
        ->expectsOutputToContain('Running instituta:sync-permissions')
        ->assertSuccessful();

    expect(is_file($packageManifest))->toBeFalse()
        ->and(is_file($serviceManifest))->toBeFalse();
});

it('leaves only declared settings behind, so settings:verify passes after an upgrade', function (): void {
    useSharedLockStore();
    Process::fake();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();

    expect(DB::table('settings')->where('group', 'upgrades')->orderBy('key')->pluck('key')->all())
        ->toBe([ResetLegacySourceSharingAction::MARKER_KEY, ReindexNativeSectionAnchorsAction::MARKER_KEY, SettingsRepositoryService::OUTBOUND_ENCRYPTION_UPGRADED]);
    $this->artisan('settings:verify')->assertSuccessful();
});

/** @param array<string, string> $headers */
function legacyOutboundHeaders(array $headers): string
{
    $legacyKeyId = substr(hash_hmac('sha256', 'qiick-outbound-key-id', Crypt::getKey()), 0, 16);

    // An rc.5 database still holds legacy values when Outbound's conversion migration runs, so it has no completion record.
    DB::table('webhook_encryption_conversions')->delete();

    return implode(':', ['v1', config('app.cipher'), $legacyKeyId, Crypt::encryptString(json_encode($headers, JSON_THROW_ON_ERROR))]);
}

it('re-encrypts rc.5 webhook headers once and refuses legacy values on later upgrades', function (): void {
    useSharedLockStore();
    Process::fake();

    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.test']);
    $headers = ['X-Example' => 'fixture'];
    $legacyHeaders = legacyOutboundHeaders($headers);
    $storedEndpoint = DB::table('webhook_endpoints')->where('id', $endpoint->id);
    $storedEndpoint->update(['headers' => $legacyHeaders]);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();

    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($endpoint->refresh()->headers)->toBe($headers);

    $storedEndpoint->update(['headers' => $legacyHeaders]);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->doesntExpectOutputToContain('Running outbound:reencrypt')
        ->expectsOutputToContain('Outbound validation failed')
        ->assertFailed();

    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($storedEndpoint->value('headers'))->toBe($legacyHeaders);

    config(['outbound.encryption.should_accept_legacy' => true]);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION')
        ->assertFailed();

    expect($storedEndpoint->value('headers'))->toBe($legacyHeaders);
});

it('rolls back outbound re-encryption and its marker when strict validation fails', function (): void {
    useSharedLockStore();
    Process::fake();

    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.test']);
    $headers = ['X-Example' => 'fixture'];
    $legacyHeaders = legacyOutboundHeaders($headers);
    $storedEndpoint = DB::table('webhook_endpoints')->where('id', $endpoint->id);
    $storedEndpoint->update(['headers' => $legacyHeaders]);
    config(['outbound.webhooks.scope_column' => 'missing_scope_column']);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->expectsOutputToContain('The legacy conversion did not complete')
        ->assertFailed();

    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($storedEndpoint->value('headers'))->toBe($legacyHeaders)
        ->and(DB::table('settings')->where('group', 'upgrades')->where('key', SettingsRepositoryService::OUTBOUND_ENCRYPTION_UPGRADED)->exists())->toBeFalse();

    config(['outbound.webhooks.scope_column' => null]);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();

    expect($endpoint->refresh()->headers)->toBe($headers);
});

it('skips key:generate when APP_KEY is already present on disk', function (): void {
    $envBackup = null;
    $envPath = base_path('.env');

    if (File::exists($envPath)) {
        $envBackup = File::get($envPath);
    }

    try {
        $existingKey = 'base64:'.base64_encode(random_bytes(32));
        File::put($envPath, "APP_KEY={$existingKey}\nAPP_NAME=Instituta\nAPP_URL=http://localhost\n");

        $this->artisan('instituta:install', [
            '--write-env' => true,
            '--no-npm' => true,
            '--no-owner' => true,
        ])
            ->expectsOutputToContain('APP_KEY already set; skipping key:generate.')
            ->assertSuccessful();

        expect(File::get($envPath))->toContain('APP_KEY='.$existingKey);
    } finally {
        if ($envBackup === null) {
            File::delete($envPath);
        } else {
            File::put($envPath, $envBackup);
        }
    }
});

it('writes a non-empty APP_KEY when --force copies an empty key from .env.example', function (): void {
    $envBackup = null;
    $envPath = base_path('.env');

    if (File::exists($envPath)) {
        $envBackup = File::get($envPath);
    }

    try {
        // Stale in-memory key must not skip generation after --force rewrites .env.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->artisan('instituta:install', [
            '--force' => true,
            '--write-env' => true,
            '--no-npm' => true,
        ])->expectsOutputToContain('php artisan instituta:setup-link')->assertSuccessful();

        $env = File::get($envPath);

        expect($env)->toMatch('/^APP_KEY=.+/m')
            ->and($env)->not->toMatch('/^APP_KEY=\s*$/m');
        $this->assertDatabaseCount('users', 0);
    } finally {
        if ($envBackup === null) {
            File::delete($envPath);
        } else {
            File::put($envPath, $envBackup);
        }
    }
});

it('stops an upgrade before the first change when the audit environment is unusable', function (array $config, string $message): void {
    config($config);
    Process::fake();
    Event::fake([MigrationsStarted::class, NoPendingMigrations::class]);

    $this->artisan('instituta:upgrade')
        ->expectsOutputToContain($message)
        ->doesntExpectOutputToContain('Running migrate')
        ->assertFailed();

    Event::assertNotDispatched(MigrationsStarted::class);
    Event::assertNotDispatched(NoPendingMigrations::class);
})->with([
    'locks of one process' => [['cache.default' => 'array'], 'CACHE_STORE'],
    'no locks' => [['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']], 'CACHE_STORE'],
    'unusable APP_KEY beside a dedicated chain key' => [['cache.default' => 'database', 'audit.chain.key' => str_repeat('k', 32), 'app.key' => 'short'], 'cipher'],
    'not enough room to seal' => [['cache.default' => 'database', 'instituta.activity_retention.seal_max_megabytes' => -1], 'INSTITUTA_ACTIVITY_SEAL_MAX_MB'],
    'blank chain key' => [['cache.default' => 'database', 'audit.chain.key' => ''], 'audit.chain.key'],
]);

it('lets an upgrade complete an activity log table that is not ready yet', function (): void {
    useSharedLockStore();
    Process::fake();
    Schema::table('activity_log', static fn (Blueprint $table) => $table->dropIndex('activity_log_content_hash_index'));
    DB::table('migrations')->where('migration', '2026_12_22_210000_adopt_audit_activity_log_schema')->delete();
    expect(Audit::readiness()->isReady)->toBeFalse();

    $this->artisan('instituta:upgrade')->assertSuccessful();

    expect(Audit::readiness()->isReady)->toBeTrue();
});

/** A chain sealed before audit rc.14, whose oldest entry that release's purge may have removed: no receipt, no evidence yet. */
function chainSealedByAnEarlierRelease(bool $isOldestPurged = true): void
{
    foreach (['purged', 'kept', 'newest'] as $description) {
        activity('default')->log($description);
    }
    test()->travel(10)->minutes();
    test()->artisan('audit:seal')->assertSuccessful();

    if ($isOldestPurged) {
        DB::table('activity_log')->where('description', 'purged')->delete();
    }
    DB::table('audit_chain_evidence')->delete();
    DB::table('activity_log')->update(['retention_digest' => null]);
}

/** `audit:verify` exits 2 while an initialisation awaits review. */
const AUDIT_VERIFY_PENDING_INITIALISATION = 2;

/** Records the reviewed acknowledgement of every initialisation that audit:verify lists as pending. */
function acknowledgeAuditInitialisations(): void
{
    Artisan::call('audit:verify', ['--json' => true]);
    $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
    $reviewer = User::factory()->create();

    foreach ($report['initialisations'] as $records) {
        foreach ($records as $record) {
            if (! $record['is_acknowledged']) {
                Audit::acknowledgeChainInitialisation($record['organisation_id'], $record['sequence'], 'Compared with the backup taken before the upgrade.', $reviewer);
            }
        }
    }
}

function migrateAuditEvidence(): void
{
    (require database_path('migrations/2026_12_27_220000_add_audit_chain_evidence.php'))->up();
}

it('finishes the upgrade with a review step for gaps of an earlier purge and verifies once they are reviewed', function (): void {
    useSharedLockStore();
    Process::fake();
    chainSealedByAnEarlierRelease();
    migrateAuditEvidence();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('historical gaps awaiting attribution and review')
        ->expectsOutputToContain("Audit::acknowledgeHistoricalGaps(null, [1], '', \$reviewer);")
        ->assertSuccessful();

    // The printed call cannot be run as it stands: the reason has to be written first.
    expect(fn () => Audit::acknowledgeHistoricalGaps(null, [1], '', User::factory()->create()))->toThrow(InvalidArgumentException::class);

    $this->artisan('audit:verify', ['--json' => true])->assertFailed();
    Artisan::call('audit:verify', ['--json' => true]);
    $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
    expect($report['breaks'])->toBe([])
        ->and($report['reviews'])->toHaveCount(1);
    $gaps = array_values($report['reviews'])[0];

    Audit::acknowledgeHistoricalGaps(null, array_column($gaps, 'first_position'), 'Compared with the backup taken before the upgrade.', User::factory()->create());

    // The evidence migration also recorded its initialisation of the chain, which awaits its own review.
    $this->artisan('audit:verify')->assertExitCode(AUDIT_VERIFY_PENDING_INITIALISATION);
    acknowledgeAuditInitialisations();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('shows the audit reviews of the fresh worker when the upgrade started from a cached configuration', function (): void {
    useSharedLockStore();
    chainSealedByAnEarlierRelease();
    migrateAuditEvidence();
    $cachedConfigurationPath = sys_get_temp_dir().'/instituta-upgrade-'.bin2hex(random_bytes(6)).'-config.php';
    File::put($cachedConfigurationPath, "<?php return ['app' => ['env' => 'testing']];\n");
    putenv('APP_CONFIG_CACHE='.$cachedConfigurationPath);
    $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = $cachedConfigurationPath;
    $this->app->instance('config_loaded_from_cache', true);
    // The fresh worker and the parent's audit:verify run in this process against the same database; the worker's output is never relayed.
    Process::fake(function (PendingProcess $process): FakeProcessResult {
        if (str_contains(implode(' ', (array) $process->command), 'audit:verify')) {
            $report = new BufferedOutput;
            $exitCode = Artisan::call('audit:verify', ['--json' => true], new OutputStyle(new ArrayInput([]), $report));

            return Process::result($report->fetch(), exitCode: $exitCode);
        }
        if (! str_contains(implode(' ', (array) $process->command), 'instituta:upgrade')) {
            return Process::result();
        }
        app()->instance('config_loaded_from_cache', false);
        putenv(UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE.'=1');

        try {
            // Its own command instance: Artisan's shared one would take over the output of the parent.
            $worker = app(UpgradeCommand::class);
            $worker->setLaravel(app());
            $worker->setApplication(Artisan::all()['audit:verify']->getApplication());
            $exitCode = $worker->run(new ArrayInput(['--no-migrate' => true]), new OutputStyle(new ArrayInput([]), new BufferedOutput));
        } finally {
            putenv(UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE);
        }

        return Process::result(output: 'Internal worker output', exitCode: $exitCode);
    });

    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true])
            ->expectsOutputToContain('continuing in a fresh process')
            ->expectsOutputToContain('historical gaps awaiting attribution and review')
            ->expectsOutputToContain('chain instance: seal positions 1-1')
            ->expectsOutputToContain("Audit::acknowledgeHistoricalGaps(null, [1], '', \$reviewer);")
            ->doesntExpectOutputToContain('Internal worker output')
            ->assertSuccessful();
    } finally {
        putenv('APP_CONFIG_CACHE');
        unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);
        File::delete($cachedConfigurationPath);
    }

    $this->artisan('audit:verify', ['--json' => true])->assertFailed();
});

it('upgrades sealed entries from before the evidence table without losing or changing any', function (): void {
    useSharedLockStore();
    Process::fake();
    chainSealedByAnEarlierRelease(isOldestPurged: false);
    $before = DB::table('activity_log')->orderBy('id')->get(['public_id', 'description', 'chain_position', 'content_hash', 'previous_hash'])->all();
    migrateAuditEvidence();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->doesntExpectOutputToContain('historical gaps awaiting attribution and review')
        ->expectsOutputToContain('audit chain initialisations await review')
        ->expectsOutputToContain('Audit::acknowledgeChainInitialisation(null, ')
        ->assertSuccessful();

    // The signed rows keep their content; the migration seals one initialisation entry after them.
    expect(DB::table('activity_log')->whereIn('public_id', array_column($before, 'public_id'))->orderBy('id')->get(['public_id', 'description', 'chain_position', 'content_hash', 'previous_hash'])->all())->toEqual($before)
        ->and(DB::table('activity_log')->whereNotNull('chain_position')->whereNull('retention_digest')->exists())->toBeFalse();
    $this->artisan('audit:verify')->assertExitCode(AUDIT_VERIFY_PENDING_INITIALISATION);
    acknowledgeAuditInitialisations();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('aborts the upgrade when an audit chain is broken', function (): void {
    useSharedLockStore();
    Process::fake();
    activity('default')->log('sealed');
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    DB::table('activity_log')->where('description', 'sealed')->update(['description' => 'changed']);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('The audit log does not verify')
        ->doesntExpectOutputToContain('Upgrade complete, with one manual step')
        ->assertFailed();
});
