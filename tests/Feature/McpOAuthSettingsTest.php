<?php

declare(strict_types=1);

use App\Models\Activity as ApplicationActivity;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Qiick\McpOAuth\RetiredEnvironmentGuard;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('shows instance administrators the enabled OAuth setting and canonical MCP URL', function (): void {
    config(['app.url' => 'https://brain.example.com']);
    $admin = grantInstanceSuperAdmin(User::factory()->create());

    $this->actingAs($admin)->get(route('instance.integrations.edit'))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('settings/integrations')
        ->where('mcpOAuth.isAllowed', true)
        ->where('mcpOAuth.isCimdEnabled', true)
        ->where('mcpOAuth.url', 'https://brain.example.com/mcp'));
});

it('blocks non-admin OAuth settings writes', function (): void {
    $this->actingAs(User::factory()->create())
        ->put(route('instance.integrations.mcp-oauth.update'), ['is_allowed' => false])
        ->assertForbidden();

    expect(Activity::query()->where('event', 'mcp_oauth_disabled')->exists())->toBeFalse();
});

it('explains why OAuth is unavailable on a public HTTP instance', function (): void {
    config(['app.url' => 'http://brain.example.com']);
    $admin = grantInstanceSuperAdmin(User::factory()->create());

    $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
    $this->actingAs($admin)->get(route('instance.integrations.edit'))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('mcpOAuth.hasValidIssuer', false));

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('instance.integrations.mcp-oauth.update'), ['is_allowed' => true])
        ->assertSessionHasErrors(['is_allowed' => 'APP_URL must be an HTTPS origin. HTTP is allowed only on localhost, 127.0.0.1 or [::1].']);
});

it('audits a validated administrator change and refuses new OAuth requests while off', function (): void {
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $url = route('instance.integrations.mcp-oauth.update');
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    $this->putJson($url, ['is_allowed' => 'invalid'])->assertUnprocessable()
        ->assertJsonValidationErrors('is_allowed');

    $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
    expect(DB::table('oauth_signing_keys')->count())->toBe(1);
    $this->artisan('mcp-oauth:check')->expectsOutput('Admin setting: on')->assertSuccessful();

    $this->put($url, ['is_allowed' => false])->assertRedirect(route('instance.integrations.edit'));
    $event = Activity::query()->where('event', 'mcp_oauth_disabled')->sole();
    expect($event->causer?->is($admin))->toBeTrue()
        ->and($event->properties->get('user_public_id'))->toBe($admin->public_id);
    $this->artisan('mcp-oauth:check')->expectsOutput('Admin setting: off')->assertSuccessful();
    $this->getJson('/oauth/authorize')->assertNotFound();
    $this->postJson('/oauth/token')->assertNotFound();

    $this->put($url, ['is_allowed' => true])->assertRedirect(route('instance.integrations.edit'));
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
    expect(Activity::query()->where('event', 'mcp_oauth_enabled')->exists())->toBeTrue();
});

it('lets the administrator suspend CIMD independently and audits both choices', function (): void {
    config(['app.url' => 'https://brain.example.com']);
    $discovery = '/.well-known/oauth-authorization-server';
    $url = route('instance.integrations.mcp-oauth.update');

    $this->artisan('mcp-oauth:check')->expectsOutput('CIMD: on')->assertSuccessful();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
    $this->actingAs(User::factory()->create())->putJson($url, ['is_cimd_allowed' => false])->assertForbidden();

    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()]);
    $this->putJson($url, ['is_cimd_allowed' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('is_cimd_allowed');
    $this->put($url, ['is_cimd_allowed' => false])->assertRedirect(route('instance.integrations.edit'));

    expect(Activity::query()->where('event', 'mcp_cimd_disabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()
        ->assertJsonMissingPath('client_id_metadata_document_supported')
        ->assertJsonPath('registration_endpoint', 'https://brain.example.com/oauth/register');

    $this->put($url, ['is_cimd_allowed' => true])->assertRedirect(route('instance.integrations.edit'));
    expect(Activity::query()->where('event', 'mcp_cimd_enabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
});

it('saves both switches together and audits only the ones sent', function (): void {
    config(['app.url' => 'https://brain.example.com']);
    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $url = route('instance.integrations.mcp-oauth.update');
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()]);

    $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['is_allowed', 'is_cimd_allowed']);
    $this->put($url, ['is_cimd_allowed' => false])->assertSessionDoesntHaveErrors();
    expect(Activity::query()->whereIn('event', ['mcp_oauth_enabled', 'mcp_oauth_disabled'])->exists())->toBeFalse();

    $this->put($url, ['is_allowed' => false, 'is_cimd_allowed' => true])->assertSessionDoesntHaveErrors();
    $settings = app(SettingsRepositoryService::class);
    expect($settings->isMcpOAuthAllowed())->toBeFalse()->and($settings->isMcpCimdAllowed())->toBeTrue()
        ->and(Activity::query()->where('event', 'mcp_oauth_disabled')->count())->toBe(1);
});

it('preserves an audited CIMD opt-out when upgrading and on retries', function (): void {
    useSharedLockStore();
    Process::fake();
    config(['app.url' => 'https://brain.example.com']);
    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('instance.integrations.mcp-oauth.update'), ['is_cimd_allowed' => false])->assertRedirect();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();
    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();

    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonMissingPath('client_id_metadata_document_supported');
    expect(Activity::query()->where('event', 'mcp_cimd_disabled')->sole()->causer?->is($administrator))->toBeTrue()
        ->and(app(SettingsRepositoryService::class)->all()[SettingsRepositoryService::MCP_CIMD_ALLOWED])->toBeFalse();
});

it('allows product build commands and keeps a cached refusal after the retired switch is removed', function (): void {
    $configuration = new Repository;
    $server = $_SERVER;
    putenv('MCP_OAUTH_CIMD_ENABLED=false');

    try {
        foreach (['instituta:record-build', 'wayfinder:generate'] as $command) {
            $_SERVER['argv'] = ['artisan', $command];
            LegacyMcpOAuthEnvironmentService::prepare($this->app, $command);
            expect(RetiredEnvironmentGuard::isAllowedMaintenanceProcess())->toBeTrue();
        }

        $_SERVER['argv'] = ['artisan', 'config:cache'];
        RetiredEnvironmentGuard::assertMayBoot($configuration);

        expect(LegacyMcpOAuthEnvironmentService::optOuts())->toBe([
            SettingsRepositoryService::MCP_CIMD_ALLOWED => 'MCP_OAUTH_CIMD_ENABLED',
        ]);

        putenv('MCP_OAUTH_CIMD_ENABLED');
        $_SERVER['argv'] = ['artisan', 'queue:work'];
        expect(fn () => RetiredEnvironmentGuard::assertMayBoot($configuration))
            ->toThrow(InvalidArgumentException::class, 'MCP_OAUTH_CIMD_ENABLED was removed');
    } finally {
        $_SERVER = $server;
        putenv('MCP_OAUTH_CIMD_ENABLED');
    }
});

it('carries retired environment opt-outs into durable settings and audits only the first upgrade', function (): void {
    useSharedLockStore();
    Process::fake();
    config(['app.url' => 'https://brain.example.com']);
    $settings = app(SettingsRepositoryService::class);
    expect($settings->isMcpOAuthAllowed())->toBeTrue()
        ->and($settings->isMcpCimdAllowed())->toBeTrue();

    putenv('MCP_OAUTH_ENABLED=false');
    putenv('MCP_OAUTH_CIMD_ENABLED=off');

    try {
        foreach (range(1, 2) as $attempt) {
            $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])
                ->expectsOutputToContain('Legacy MCP OAuth opt-outs are preserved in Settings.')
                ->assertSuccessful();
        }
    } finally {
        putenv('MCP_OAUTH_ENABLED');
        putenv('MCP_OAUTH_CIMD_ENABLED');
    }

    expect($settings->isMcpOAuthAllowed())->toBeFalse()
        ->and($settings->isMcpCimdAllowed())->toBeFalse();
    $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();

    foreach (['mcp_oauth_disabled' => 'MCP_OAUTH_ENABLED', 'mcp_cimd_disabled' => 'MCP_OAUTH_CIMD_ENABLED'] as $name => $variable) {
        $event = Activity::query()->where('event', $name)->sole();
        expect($event->properties->get('source'))->toBe('upgrade')
            ->and($event->properties->get('legacy_variable'))->toBe($variable);
    }
});

it('rolls back the legacy settings batch if the audit cannot be saved', function (): void {
    useSharedLockStore();
    Process::fake();
    ApplicationActivity::creating(static function (ApplicationActivity $activity): void {
        if ($activity->event === 'mcp_cimd_disabled') {
            throw new RuntimeException('Audit storage unavailable.');
        }
    });

    putenv('MCP_OAUTH_ENABLED=false');
    putenv('MCP_OAUTH_CIMD_ENABLED=false');

    try {
        expect(fn () => $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->run())
            ->toThrow(RuntimeException::class, 'Audit storage unavailable.');
    } finally {
        putenv('MCP_OAUTH_ENABLED');
        putenv('MCP_OAUTH_CIMD_ENABLED');
    }

    $settings = app(SettingsRepositoryService::class);
    expect($settings->isMcpOAuthAllowed())->toBeTrue()
        ->and($settings->isMcpCimdAllowed())->toBeTrue()
        ->and(Activity::query()->where('event', 'mcp_oauth_disabled')->exists())->toBeFalse();
});

it('preserves a stored OAuth binding from the previous package pin during upgrade', function (): void {
    $connectionName = 'local_oauth_upgrade';
    config()->set('database.connections.'.$connectionName, ['driver' => 'sqlite', 'database' => ':memory:']);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection($connectionName);

    try {
        Schema::create('oauth_grant_bindings', function (Blueprint $table): void {
            $table->string('grant_id')->primary();
            $table->string('passport_binding_key');
        });
        DB::table('oauth_grant_bindings')->insert(['grant_id' => 'existing', 'passport_binding_key' => 'binding']);

        $migration = require __DIR__.'/../../database/migrations/2026_12_07_105904_expand_existing_mcp_oauth_schema.php';
        $migration->up();
        $migration->up();

        $binding = DB::table('oauth_grant_bindings')->sole();
        expect($binding->passport_binding_key)->toBe('binding')
            ->and($binding->schema_version)->toBe(1)
            ->and($binding->revocation_reason)->toBeNull()
            ->and($binding->metadata)->toBeNull()
            ->and($binding->updated_at)->toBeNull();
    } finally {
        DB::setDefaultConnection($default);
        DB::purge($connectionName);
    }
});
