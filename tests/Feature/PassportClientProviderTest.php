<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\ClientRepository;

const PASSPORT_CLIENT_PROVIDER_MIGRATION = 'database/migrations/2027_01_01_100000_bind_legacy_passport_clients_to_users.php';

it('binds new Passport CLI clients to the sign-in provider and preserves explicitly supplied providers', function (): void {
    $this->artisan('passport:client', [
        '--name' => 'CLI client',
        '--public' => true,
        '--redirect_uri' => 'https://client.example.com/callback',
    ])->assertSuccessful();

    $explicitClient = app(ClientRepository::class)->createPersonalAccessGrantClient('Explicit client', 'password-recovery');

    $this->assertDatabaseHas('oauth_clients', ['name' => 'CLI client', 'provider' => 'users']);
    $this->assertDatabaseHas('oauth_clients', ['id' => $explicitClient->id, 'provider' => 'password-recovery']);
});

it('backfills legacy Passport clients and leaves existing bindings intact on repeated runs', function (): void {
    $repository = app(ClientRepository::class);
    $legacyClient = $repository->createAuthorizationCodeGrantClient('Legacy client', ['https://client.example.com/callback']);
    $explicitClient = $repository->createPersonalAccessGrantClient('Explicit client', 'users');
    DB::table('oauth_clients')->where('id', $legacyClient->id)->update(['provider' => null, 'revoked' => true]);
    $this->artisan('mcp-oauth:check')
        ->expectsOutput('Export and erasure: refused, a user key may name more than one person')
        ->assertSuccessful();
    Log::spy();

    app(Migrator::class)->getRepository()->delete((object) ['migration' => pathinfo(PASSPORT_CLIENT_PROVIDER_MIGRATION, PATHINFO_FILENAME)]);
    $this->artisan('migrate', ['--path' => [PASSPORT_CLIENT_PROVIDER_MIGRATION], '--force' => true])->assertSuccessful();
    $migration = require base_path(PASSPORT_CLIENT_PROVIDER_MIGRATION);
    $migration->up();

    $this->assertDatabaseHas('oauth_clients', ['id' => $legacyClient->id, 'provider' => 'users', 'revoked' => true]);
    $this->assertDatabaseHas('oauth_clients', ['id' => $explicitClient->id, 'provider' => 'users']);
    Log::shouldHaveReceived('info')->with('Passport client provider backfill completed.', ['updated_count' => 1])->once();
    Log::shouldHaveReceived('info')->with('Passport client provider backfill completed.', ['updated_count' => 0])->once();
    $this->artisan('mcp-oauth:check')
        ->expectsOutput('Export and erasure: ready for user provider [users]')
        ->assertSuccessful();
});

it('leaves legacy client providers unset when another provider can authenticate', function (array $configuration): void {
    $legacyClient = app(ClientRepository::class)->createClientCredentialsGrantClient('Legacy client');
    DB::table('oauth_clients')->where('id', $legacyClient->id)->update(['provider' => null]);
    config($configuration);
    Log::spy();

    $migration = require base_path(PASSPORT_CLIENT_PROVIDER_MIGRATION);
    $migration->up();

    $this->assertDatabaseHas('oauth_clients', ['id' => $legacyClient->id, 'provider' => null]);
    Log::shouldHaveReceived('warning')->with('Passport client provider backfill skipped because the user provider is ambiguous.', ['updated_count' => 0])->once();
})->with([
    'extra provider' => [['auth.providers.customers' => ['driver' => 'database', 'table' => 'customers']]],
    'recovery provider used by an authentication guard' => [['auth.guards.api' => ['driver' => 'passport', 'provider' => 'password-recovery']]],
    'recovery provider backed by another model' => [['auth.providers.password-recovery.model' => 'App\\Models\\Customer']],
]);
