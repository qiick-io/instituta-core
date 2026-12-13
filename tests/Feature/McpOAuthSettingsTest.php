<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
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
    expect($event->causer?->is($admin))->toBeTrue();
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
    $url = route('instance.integrations.mcp-oauth.cimd.update');

    $this->artisan('mcp-oauth:check')->expectsOutput('CIMD: on')->assertSuccessful();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
    $this->actingAs(User::factory()->create())->putJson($url, ['is_allowed' => false])->assertForbidden();

    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()]);
    $this->putJson($url, ['is_allowed' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('is_allowed');
    $this->put($url, ['is_allowed' => false])->assertRedirect(route('instance.integrations.edit'));

    expect(Activity::query()->where('event', 'mcp_cimd_disabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()
        ->assertJsonMissingPath('client_id_metadata_document_supported')
        ->assertJsonPath('registration_endpoint', 'https://brain.example.com/oauth/register');

    $this->put($url, ['is_allowed' => true])->assertRedirect(route('instance.integrations.edit'));
    expect(Activity::query()->where('event', 'mcp_cimd_enabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
});

it('preserves a legacy opt-out before and after the audited one-time upgrade', function (): void {
    Process::fake();
    config(['app.url' => 'https://brain.example.com', 'mcp-oauth.cimd.enabled' => 'false']);
    $discovery = '/.well-known/oauth-authorization-server';
    $this->getJson($discovery)->assertOk()->assertJsonMissingPath('client_id_metadata_document_supported');
    $this->artisan('mcp-oauth:check')
        ->expectsOutput('CIMD: off')
        ->expectsOutput('MCP_OAUTH_CIMD_ENABLED (mcp-oauth.cimd.enabled) was removed and is still set to off, so CIMD stays off. Remove it from .env and config/mcp-oauth.php, then use the product admin setting (UPGRADING.md).')
        ->assertFailed();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();
    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();

    $event = Activity::query()->where('event', 'mcp_cimd_disabled')->sole();
    expect($event->properties->get('source'))->toBe('upgrade')
        ->and($event->causer_id)->toBeNull();

    config(['mcp-oauth.cimd' => Arr::except((array) config('mcp-oauth.cimd'), ['enabled'])]);
    $this->getJson($discovery)->assertOk()->assertJsonMissingPath('client_id_metadata_document_supported');
    expect(app(SettingsRepositoryService::class)->all()[SettingsRepositoryService::MCP_CIMD_ALLOWED])->toBeFalse();

    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('instance.integrations.mcp-oauth.cimd.update'), ['is_allowed' => true])->assertRedirect();

    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);

    // A legacy key left in place keeps CIMD off (fail-safe) until it is removed, but never re-seeds the opt-out.
    config(['mcp-oauth.cimd.enabled' => false]);
    $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();
    $this->getJson($discovery)->assertOk()->assertJsonMissingPath('client_id_metadata_document_supported');
    config(['mcp-oauth.cimd' => Arr::except((array) config('mcp-oauth.cimd'), ['enabled'])]);
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
    expect(Activity::query()->where('event', 'mcp_cimd_disabled')->count())->toBe(1);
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
