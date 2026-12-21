<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CreateApiKeyAction;
use App\Actions\ProvisionFirstOwnerAction;
use App\Actions\ReconcileNativeSourcesAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Console\Concerns\ManagesDotEnvTrait;
use App\Data\FirstOwnerData;
use App\Data\ProvisionedFirstOwnerData;
use App\Models\Organisation;
use App\Models\User;
use App\Services\InitialSuperAdminPasswordService;
use App\Services\NpmRegistryEgressService;
use App\Services\SetupTokenService;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * First-run installer for a fresh Instituta tree (CI and operators).
 */
#[AsCommand(name: 'instituta:install')]
class InstallCommand extends Command
{
    use ManagesDotEnvTrait;

    public const string RUNTIME_CONFIGURATION_BINDING = 'instituta.install.has_runtime_configuration';

    protected $signature = 'instituta:install
        {--force : Allow overwriting an existing .env}
        {--write-env : Allow .env writes on production or runtime-configured hosts}
        {--no-npm : Skip npm install / build}
        {--no-owner : Defer owner creation to the browser (the default)}
        {--app-name=Instituta : Application name written to APP_NAME}
        {--app-url=http://localhost : Application URL written to APP_URL}
        {--stack=minimal : Queue/cache profile: minimal (database) or redis}
        {--org-name=Instituta : Organisation display name}
        {--org-slug= : Organisation slug (default: slug of --org-name)}
        {--company-name= : Own company display name (defaults to --org-name)}
        {--owner-name=Owner : Owner user display name}
        {--owner-email=owner@instituta.local : Owner user e-mail}
        {--owner-password= : Explicitly opt into legacy CLI owner bootstrap with this password}';

    protected $description = 'First-run setup: write .env, migrate and optionally build the frontend (CI: --no-interaction --force)';

    public function handle(
        CreateApiKeyAction $createApiKey,
        ProvisionFirstOwnerAction $provisionOwner,
        SetupTokenService $setupTokens,
        InitialSuperAdminPasswordService $passwordValidation,
    ): int {
        $force = (bool) $this->option('force');
        $stack = (string) $this->option('stack');

        if (! in_array($stack, ['minimal', 'redis'], true)) {
            $this->error('Invalid --stack. Use minimal or redis.');

            return self::FAILURE;
        }

        $envPath = base_path('.env');
        // A checkout with no configuration falls back to the framework's production label.
        $isConfiguredProduction = (File::exists($envPath) || app()->configurationIsCached()) && $this->looksLikeProduction();

        if (! $this->option('write-env') && ($isConfiguredProduction || $this->hasManagedEnvironment())) {
            $this->error('Refusing to write .env on a production or runtime-configured host without --write-env. Run php artisan instituta:setup-link to create the first owner.');

            return self::FAILURE;
        }

        if (! File::exists(base_path('.env.example'))) {
            $this->error('.env.example missing.');

            return self::FAILURE;
        }

        if (! File::exists($envPath) || $force) {
            File::copy(base_path('.env.example'), $envPath);
            $this->info('Wrote .env from .env.example');
        }

        $env = File::get($envPath);
        $env = $this->setEnv($env, 'APP_NAME', (string) $this->option('app-name'));
        $env = $this->setEnv($env, 'APP_URL', (string) $this->option('app-url'));
        $env = $this->applyStack($env, $stack);
        File::put($envPath, $env);
        $this->line('Applied APP_NAME, APP_URL and --stack='.$stack);

        $sqlite = database_path('database.sqlite');

        if (! File::exists($sqlite)) {
            File::put($sqlite, '');
            $this->line('Created database/database.sqlite');
        }

        // Read the key from the .env on disk. config('app.key') can still hold a
        // previous process value after --force rewrites an empty APP_KEY from .env.example.
        $existingKey = $this->appKeyFromEnvFile(File::get($envPath));

        if ($existingKey === '') {
            // key:generate replaces only the config's current APP_KEY value in .env.
            // Clear a stale in-memory key so an empty APP_KEY= line (from .env.example) matches.
            config(['app.key' => '']);

            if ($this->call('key:generate', ['--force' => true]) !== self::SUCCESS) {
                return self::FAILURE;
            }
        } else {
            $this->line('APP_KEY already set; skipping key:generate.');
        }

        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->call('storage:link');

        if ($this->call('instituta:sync-permissions') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);

        if (! $this->option('no-owner') && filled($this->option('owner-password'))) {
            $boot = $this->bootstrapOwner($createApiKey, $provisionOwner, $setupTokens, $passwordValidation);

            if ($boot !== self::SUCCESS) {
                return $boot;
            }
        }

        if ($this->callSilently('access:check') !== self::SUCCESS) {
            $this->error('Access validation failed. Run php artisan access:check for details.');

            return self::FAILURE;
        }

        if ($this->callSilently('instituta:check') !== self::SUCCESS) {
            $this->error('Instituta validation failed. Run php artisan instituta:check for details.');

            return self::FAILURE;
        }

        app(ReconcileNativeSourcesAction::class)->execute();

        if (! $this->option('no-npm')) {
            $this->info('npm ci…');
            $npm = app(NpmRegistryEgressService::class);
            try {
                $command = $npm->installCommand(File::get(base_path('package-lock.json')));
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $install = Process::path(base_path())->env($npm->environment())->timeout(600)->run($command);

            if ($install->failed()) {
                $this->error($install->errorOutput());

                return self::FAILURE;
            }

            $this->info('npm run build…');
            $build = Process::path(base_path())->timeout(600)->run(['npm', '--ignore-scripts', 'run', 'build']);

            if ($build->failed()) {
                $this->error($build->errorOutput());

                return self::FAILURE;
            }
        }

        $this->info('Instituta install complete.');

        if (! $setupTokens->isClosed()) {
            $this->line('Run php artisan instituta:setup-link to create the first owner in the browser.');
        }

        return self::SUCCESS;
    }

    private function applyStack(string $env, string $stack): string
    {
        if ($stack === 'minimal') {
            $env = $this->setEnv($env, 'QUEUE_CONNECTION', 'database');
            $env = $this->setEnv($env, 'CACHE_STORE', 'database');
            $env = $this->setEnv($env, 'SESSION_DRIVER', 'database');
            $env = $this->setEnv($env, 'BROADCAST_CONNECTION', 'log');

            return $env;
        }

        $env = $this->setEnv($env, 'QUEUE_CONNECTION', 'redis');
        $env = $this->setEnv($env, 'CACHE_STORE', 'redis');
        $env = $this->setEnv($env, 'SESSION_DRIVER', 'database');
        $env = $this->setEnv($env, 'BROADCAST_CONNECTION', 'reverb');

        return $env;
    }

    private function bootstrapOwner(
        CreateApiKeyAction $createApiKey,
        ProvisionFirstOwnerAction $provisionOwner,
        SetupTokenService $setupTokens,
        InitialSuperAdminPasswordService $passwordValidation,
    ): int {
        $plainPassword = (string) $this->option('owner-password');
        $organisationName = (string) $this->option('org-name');
        $organisationSlug = (string) ($this->option('org-slug') ?: Str::slug($organisationName));
        $companyNameOption = (string) $this->option('company-name');
        $companyName = $companyNameOption !== '' ? $companyNameOption : $organisationName;
        $ownerName = (string) $this->option('owner-name');
        $ownerNameParts = preg_split('/\s+/', trim($ownerName), 2) ?: [];
        $owner = new FirstOwnerData(
            organisationName: $organisationName,
            organisationSlug: $organisationSlug,
            companyName: $companyName,
            firstName: ($ownerNameParts[0] ?? '') !== '' ? $ownerNameParts[0] : 'Owner',
            lastName: $ownerNameParts[1] ?? null,
            email: (string) $this->option('owner-email'),
            password: $plainPassword,
        );
        $reason = $passwordValidation->failureReason($plainPassword, User::passwordOwner($owner->firstName, $owner->lastName, $owner->email));

        if ($reason !== null) {
            $this->error("Refusing: {$reason}");

            return self::FAILURE;
        }

        $plainKey = null;
        $created = $setupTokens->claimFromInstaller(function () use ($provisionOwner, $createApiKey, $owner, &$plainKey): ?ProvisionedFirstOwnerData {
            if (Organisation::query()->exists()) {
                return null;
            }

            $created = $provisionOwner->execute($owner);
            $plainKey = $createApiKey->execute(
                principal: $created->principal,
                name: 'owner',
                scopeType: ScopeTypeEnum::Organisation,
                scopeId: $created->organisation->id,
                role: BrainRoleEnum::Owner,
                maxVisibility: VisibilityEnum::Restricted,
            )['plain'];

            return $created;
        });

        if ($created === null) {
            $this->warn('An account or organisation already exists. Skipping owner bootstrap.');

            return self::SUCCESS;
        }

        $this->info('Owner bootstrap complete. Store these secrets. They will be shown once.');
        $this->line('organisation: '.$created->organisation->id.' ('.$created->organisation->slug.')');
        $this->line('company: '.$created->company->id);
        $this->line('user: '.$created->user->email);
        $this->line('password: '.$plainPassword);
        $this->line('principal: '.$created->principal->id);
        $this->line('api_key: '.$plainKey);

        return self::SUCCESS;
    }

    /** Detect hosting signals from the live environment even with a stale config cache. */
    private function hasManagedEnvironment(): bool
    {
        $environment = Env::getRepository();

        // Without the pre-dotenv snapshot, the installer cannot establish that the file is safe to write.
        return ! app()->bound(self::RUNTIME_CONFIGURATION_BINDING)
            || app(self::RUNTIME_CONFIGURATION_BINDING) !== false
            || $environment->has('LARAVEL_CLOUD')
            || strtolower($environment->get('APP_ENV') ?? '') === 'production'
            || $this->option('env') === 'production';
    }

    /**
     * APP_KEY value from a .env file body (empty when missing or blank).
     */
    private function appKeyFromEnvFile(string $env): string
    {
        if (preg_match('/^APP_KEY=(.*)$/m', $env, $matches) !== 1) {
            return '';
        }

        return trim($matches[1], " \t\"'");
    }
}
