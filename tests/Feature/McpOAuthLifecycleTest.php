<?php

declare(strict_types=1);

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\RetryAccountMcpOAuthRevocationJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use PragmaRX\Google2FA\Google2FA;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Events\McpRefreshTokenReusedEvent;
use Tests\Support\PendingOAuthRevocationFixtureService;

function lifecycleGrant(User $user, Organisation $organisation, ?string $client = null): ApiKey
{
    $grant = ApiKey::factory()->create([
        'created_by' => $user->id,
        'organisation_id' => $organisation->id,
        'scope_id' => $organisation->id,
        'oauth_client_id' => $client ?? Str::uuid()->toString(),
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
    ]);

    DB::table('oauth_access_tokens')->insert([
        'id' => $grant->id, 'client_id' => $grant->oauth_client_id,
        'user_id' => $user->id, 'api_key_id' => $grant->id, 'revoked' => false,
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => $grant->id, 'access_token_id' => $grant->id, 'revoked' => false,
    ]);

    return $grant;
}

/** Challenges the request as the signed-in administrator and returns the header that confirms it. */
function lifecycleConfirmation(User $actor, string $url): array
{
    $context = test()->deleteJson($url)->assertStatus(423)->assertJsonPath('code', 'identity_confirmation_required')->json('context');

    return [RequireIdentityConfirmationMiddleware::PROOF => test()->identityProofWithAuthenticator($context, $actor)['proof']];
}

it('revokes access and refresh tokens across organisations after account security changes', function (string $method, string $route, string $reason, array $parameters): void {
    $user = User::factory()->withTwoFactor()->create();
    $first = lifecycleGrant($user, Organisation::factory()->create());
    $second = lifecycleGrant($user, Organisation::factory()->create());
    $foreign = lifecycleGrant(User::factory()->create(), Organisation::factory()->create());
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($user);
    $context = $this->json($method, route($route), $parameters)->assertStatus(423)->json('context');
    $proof = $route === 'sessions.destroy-others'
        ? $this->identityProof($context)['proof']
        : $this->identityProofWithAuthenticator($context, $user)['proof'];

    $changed = $this->json($method, route($route), $parameters, [RequireIdentityConfirmationMiddleware::PROOF => $proof]);
    expect($changed->status())->toBeIn([200, 302]);

    if ($route === 'two-factor.enable') {
        expect($first->fresh()->revoked_at)->toBeNull()
            ->and($second->fresh()->revoked_at)->toBeNull();
        $replacement = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
        $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($replacement)])->assertOk();
    }

    foreach ([$first, $second] as $grant) {
        expect($grant->fresh()->oauth_revocation_reason)->toBe($reason)
            ->and($grant->fresh()->revoked_by)->toBe($user->id)
            ->and((bool) DB::table('oauth_access_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue()
            ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue();
    }

    expect($foreign->fresh()->revoked_at)->toBeNull();
})->with([
    'sign out everywhere' => ['DELETE', 'sessions.destroy-others', 'signed_out_everywhere', []],
    'disable two-factor authentication' => ['DELETE', 'two-factor.disable', 'two_factor_disabled', []],
    'replace the authenticator secret' => ['POST', 'two-factor.enable', 'two_factor_reset', ['force' => true]],
    'reset two-factor recovery codes' => ['POST', 'two-factor.regenerate-recovery-codes', 'two_factor_reset', []],
]);

it('keeps existing grants when the user enrolls their first authenticator', function (): void {
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))->assertRedirect();

    expect($grant->fresh()->revoked_at)->toBeNull();
});

it('leaves the actor empty when a factor is disabled without a signed-in user', function (): void {
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());

    TwoFactorAuthenticationDisabled::dispatch($user);

    expect($grant->fresh()->oauth_revocation_reason)->toBe('two_factor_disabled')
        ->and($grant->fresh()->revoked_by)->toBeNull();
});

it('ends connected app access when the owner removes a passkey', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    $otherGrant = lifecycleGrant(User::factory()->create(), Organisation::factory()->create());
    $person = Principal::factory()->for($user)->create();
    $personalKey = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($user);

    $url = route('passkey.destroy', $passkey);
    $proof = lifecycleConfirmation($user, $url);
    expect($grant->fresh()->revoked_at)->toBeNull();
    $this->deleteJson($url, headers: $proof)->assertOk();

    $this->assertModelMissing($passkey);
    expect($grant->fresh()->oauth_revocation_reason)->toBe('two_factor_disabled')
        ->and($grant->fresh()->revoked_by)->toBe($user->id)
        ->and((bool) DB::table('oauth_access_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue()
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue()
        ->and($otherGrant->fresh()->revoked_at)->toBeNull()
        ->and($personalKey->fresh()->revoked_at)->toBeNull();
    $this->get(route('profile.edit'))->assertOk();
});

it('reports an incomplete OAuth sweep after removing a passkey', function (bool $expectsJson): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($user);
    $url = route('passkey.destroy', $passkey);
    $proof = lifecycleConfirmation($user, $url);
    Bus::fake([RetryAccountMcpOAuthRevocationJob::class]);
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->once()->andThrow(new RuntimeException('Store temporarily unavailable'));
    $this->app->instance(GrantStoreContract::class, $store);

    $message = 'Passkey removed. Connected app revocation is incomplete.';
    if ($expectsJson) {
        $this->deleteJson($url, headers: $proof)->assertServiceUnavailable()->assertJsonPath('message', $message);
    } else {
        $this->from(route('security.edit'))->delete($url, headers: $proof)->assertRedirect(route('security.edit'))
            ->assertInertiaFlash('toast', ['type' => 'error', 'message' => $message]);
    }

    $this->assertModelMissing($passkey);
    Bus::assertDispatched(RetryAccountMcpOAuthRevocationJob::class, fn ($job) => $job->userId === $user->id
        && $job->actorId === $user->id && $job->reason === RevocationReasonEnum::TwoFactorDisabled);
})->with(['JSON' => true, 'browser' => false]);

it('ends personal key and connected-app access when a password is reset', function (): void {
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    $person = Principal::factory()->for($user)->create();
    $key = ApiKey::factory()->create(['owner_principal_id' => $person->id]);

    $this->post(route('password.update'), [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
    ])->assertRedirect(route('login'));

    expect($grant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBe($user->id)
        ->and($key->fresh()->revocation_reason)->toBe('security')
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and((bool) DB::table('oauth_access_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue()
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue();
    $entry = Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $key->id)->sole();
    expect($entry->properties->get('reason'))->toBe('account_recovered');
});

it('revokes credentials left on inactive accounts during an upgrade', function (): void {
    useSharedLockStore();
    Process::fake();
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create(['is_active' => false]);
    $principal = app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Member);
    $key = ApiKey::factory()->create(['owner_principal_id' => $principal->id]);
    $grant = lifecycleGrant($user, $organisation);
    $activeGrant = lifecycleGrant(User::factory()->create(), $organisation);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();
    expect($user->fresh()->is_active)->toBeFalse()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($grant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBeNull()
        ->and($activeGrant->fresh()->revoked_at)->toBeNull()
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue();

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])->assertSuccessful();
    expect(Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $key->id)->count())->toBe(1);
});

it('finishes the upgrade steps before reporting incomplete connected app revocation', function (): void {
    useSharedLockStore();
    Process::fake();
    Bus::fake([RetryAccountMcpOAuthRevocationJob::class]);
    lifecycleGrant(User::factory()->create(['is_active' => false]), Organisation::factory()->create());
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->once()->andThrow(new RuntimeException('Store temporarily unavailable'));
    $this->app->instance(GrantStoreContract::class, $store);
    Cache::put('upgrade-cache-clear-probe', true);

    $this->artisan('instituta:upgrade', ['--no-migrate' => true])
        ->expectsOutputToContain('Running instituta:sync-permissions')
        ->expectsOutputToContain('Clearing caches')
        ->expectsOutputToContain('Connected app revocation for inactive accounts is incomplete. Run this upgrade again to finish.')
        ->assertExitCode(4);

    expect(Cache::get('upgrade-cache-clear-probe'))->toBeNull()
        ->and(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});

it('reports incomplete session cleanup and queues an OAuth retry', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user)->identityProof('recent');
    Bus::fake([RetryAccountMcpOAuthRevocationJob::class]);
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->once()->andThrow(new RuntimeException('Store temporarily unavailable'));
    $this->app->instance(GrantStoreContract::class, $store);

    $this->delete(route('sessions.destroy-others'))->assertRedirect(route('sessions.index'));
    $this->get(route('sessions.index'))->assertInertia(fn ($page) => $page
        ->hasFlash('toast', ['type' => 'error', 'message' => 'Browser sessions were revoked. Connected app revocation is incomplete.']));
    Bus::assertDispatched(RetryAccountMcpOAuthRevocationJob::class, fn ($job) => $job->userId === $user->id);
});

it('preserves new grants when a delayed deactivation retry sees an active account', function (): void {
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());

    $retry = new RetryAccountMcpOAuthRevocationJob($user->id, RevocationReasonEnum::SessionsRevoked, shouldOnlyRevokeInactiveAccount: true);
    $retry->handle(app(RevokeUserOAuthGrantsAction::class));

    expect($grant->fresh()->revoked_at)->toBeNull();
});

it('logs the refresh reuse event without receiving the refresh credential', function (): void {
    $client = Str::uuid()->toString();
    $grant = Str::uuid()->toString();
    event(new McpRefreshTokenReusedEvent($client, 'subject', $grant, 2));

    $entry = Activity::query()->where('event', 'oauth_refresh_token_reused')->sole();
    expect($entry->log_name)->toBe('mcp')
        ->and($entry->properties->get('grant_id'))->toBe($grant)
        ->and($entry->properties->get('client_id'))->toBe($client)
        ->and($entry->properties->get('revoked_token_count'))->toBe(2);
});

it('limits personal revoked history to the signed-in user and the last 30 days', function (): void {
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $recent = lifecycleGrant($user, $organisation);
    lifecycleGrant($user, $organisation)->forceFill(['revoked_at' => now()->subDays(30)])->save();
    lifecycleGrant(User::factory()->create(), $organisation)->forceFill(['revoked_at' => now()->subDay()])->save();
    $recent->forceFill(['revoked_at' => now()->subDays(29), 'oauth_revocation_reason' => 'two_factor_disabled'])->save();

    $this->actingAs($user)->getJson(route('mcp-oauth.connected-apps.index', ['include_revoked' => 1]))->assertOk()
        ->assertJsonCount(1, 'revokedApps')->assertJsonPath('revokedApps.0.id', $recent->id)
        ->assertJsonPath('revokedApps.0.revocationReason', 'two_factor_disabled');
});

it('filters and counts grants in the selected organisation and gates administrator revocation', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->withTwoFactor()->create());
    $member = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $other = Organisation::factory()->create();
    $active = lifecycleGrant($member, $organisation);
    $revoked = lifecycleGrant($member, $organisation, $active->oauth_client_id);
    $revoked->forceFill(['revoked_at' => now(), 'oauth_revocation_reason' => 'sessions_revoked'])->save();
    $foreign = lifecycleGrant($member, $other, $active->oauth_client_id);
    $protected = lifecycleGrant(grantInstanceSuperAdmin(User::factory()->create()), $organisation);
    $index = route('mcp-oauth.admin.grants.index', ['organisationId' => $organisation->id]);
    $revoke = fn (ApiKey $grant): string => route('mcp-oauth.admin.grants.destroy', [$organisation->id, $grant->id]);

    $this->actingAs($member)->getJson($index)->assertForbidden();
    $this->actingAs($admin)->getJson($index.'?'.http_build_query([
        'status' => 'active', 'user' => $member->public_id, 'client' => $active->oauth_client_id,
    ]))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('counts', ['active' => 1, 'revoked' => 1])
        ->assertJsonPath('grants.0.id', $active->id)->assertJsonPath('grants.0.userId', $member->public_id);
    $this->getJson($index.'?status=revoked')->assertOk()->assertJsonPath('grants.0.revocationReason', 'security');
    $this->deleteJson($revoke($protected))->assertForbidden();
    $this->deleteJson($revoke($foreign))->assertNotFound();
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($admin);
    $confirmation = lifecycleConfirmation($admin, $revoke($active));
    expect($active->fresh()->revoked_at)->toBeNull();

    // The proof is bound to one grant and works once.
    $this->deleteJson($revoke($revoked), headers: $confirmation)->assertNotFound();
    $this->deleteJson($revoke($active), headers: $confirmation)->assertNoContent();
    $this->deleteJson($revoke($active), headers: $confirmation)->assertNotFound();
    expect($active->refresh()->oauth_revocation_reason)->toBe('admin_grant')
        ->and($active->revoked_by)->toBe($admin->id);
    expect($protected->fresh()->revoked_at)->toBeNull();
});

it('marks pending grant revocations only on the requested oversight page', function (): void {
    $member = User::factory()->create();
    $owner = User::factory()->create();
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $pending = lifecycleGrant($member, $organisation);
    $foreign = lifecycleGrant($member, Organisation::factory()->create());
    PendingOAuthRevocationFixtureService::interrupt($member, $pending->id);
    PendingOAuthRevocationFixtureService::interrupt($member, $foreign->id);

    $this->actingAs($owner)->getJson(route('mcp-oauth.admin.grants.index', [$organisation->id]))
        ->assertOk()->assertJsonCount(1, 'grants')
        ->assertJsonPath('grants.0.id', $pending->id)
        ->assertJsonPath('grants.0.isPending', true);
});

it('invalidates administrator-revoked sessions and their connected app tokens with an attributed reason', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->withTwoFactor()->create());
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    DB::table('sessions')->insert(['id' => 'target-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    $url = route('users.sessions.destroy', $user);
    config(['session.driver' => 'database']);
    $this->app->make('session')->forgetDrivers();
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($admin);
    $this->deleteJson($url, headers: lifecycleConfirmation($admin, $url))->assertNoContent();
    expect(DB::table('sessions')->where('id', 'target-session')->exists())->toBeFalse()
        ->and($grant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBe($admin->id)
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeTrue();
    $this->assertDatabaseHas('activity_log', ['event' => 'browser_sessions_revoked', 'causer_id' => $admin->id, 'subject_id' => $user->id]);
});

it('allows owners to oversee grants only in the organisations they own', function (): void {
    $owner = User::factory()->withTwoFactor()->create();
    $member = User::factory()->create();
    $owned = Organisation::factory()->create();
    $other = Organisation::factory()->create();
    $access = app(GrantOrganisationAccessAction::class);
    $access->execute($owner, $owned, RoleEnum::Owner);
    $access->execute($owner, $other, RoleEnum::Member);
    $ownGrant = lifecycleGrant($member, $owned);
    $otherGrant = lifecycleGrant($member, $other);
    $index = fn (Organisation $organisation): string => route('mcp-oauth.admin.grants.index', [$organisation->id]);
    $revoke = fn (ApiKey $grant): string => route('mcp-oauth.admin.grants.destroy', [$grant->organisation_id, $grant->id]);

    $this->actingAs($owner)->get(route('mcp-oauth.connected-apps.index'), ['Accept' => 'text/html'])
        ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/connected-apps')
            ->where('adminOrganisations', [['id' => $owned->id, 'name' => $owned->name]]));
    $this->getJson($index($owned))->assertOk()->assertJsonPath('grants.0.id', $ownGrant->id);
    $this->getJson($index($other))->assertForbidden();
    $this->deleteJson($revoke($otherGrant))->assertForbidden();

    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($owner);
    $this->deleteJson($revoke($ownGrant), headers: lifecycleConfirmation($owner, $revoke($ownGrant)))->assertNoContent();
    expect($ownGrant->fresh()->oauth_revocation_reason)->toBe('admin_grant')
        ->and($otherGrant->fresh()->revoked_at)->toBeNull();
});

it('refuses an administrator proof after a password reset, on replay, from another browser, when expired and while impersonating', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $organisation = Organisation::factory()->create();
    $grant = lifecycleGrant(User::factory()->create(), $organisation);
    $url = route('mcp-oauth.admin.grants.destroy', [$organisation->id, $grant->id]);
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($admin);

    $afterReset = lifecycleConfirmation($admin, $url);
    app(ResetUserPassword::class)->reset($admin, ['password' => 'new-password-phrase', 'password_confirmation' => 'new-password-phrase']);
    $this->deleteJson($url, headers: $afterReset)->assertForbidden();
    $this->assertGuest('web');
    $admin->forceFill(['password' => 'password'])->save();
    $this->signInForConfirmation($admin)->withSession([EnsureActiveBrowserSessionMiddleware::VERSION => $admin->browser_session_version]);

    $expired = lifecycleConfirmation($admin, $url);
    $this->travel(5)->minutes();
    $this->deleteJson($url, headers: $expired)->assertStatus(423);

    $otherBrowser = lifecycleConfirmation($admin, $url);
    session()->invalidate();
    $this->signInForConfirmation($admin)->withSession([EnsureActiveBrowserSessionMiddleware::VERSION => $admin->browser_session_version]);
    $this->deleteJson($url, headers: $otherBrowser)->assertStatus(423);

    $this->signInForConfirmation($admin);
    $impersonated = lifecycleConfirmation($admin, $url);
    $this->withSession(['impersonated_by' => 1]);
    $this->deleteJson($url, headers: $impersonated)->assertForbidden();
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();

    expect($grant->fresh()->revoked_at)->toBeNull();
});

it('only offers enrolled strong confirmation methods and requests passkey user verification', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $organisation = Organisation::factory()->create();
    $grant = lifecycleGrant(User::factory()->create(), $organisation);
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($admin);
    $context = $this->deleteJson(route('mcp-oauth.admin.grants.destroy', [$organisation->id, $grant->id]))->assertStatus(423)->json('context');

    // A password alone never revokes another person's app.
    $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertForbidden();
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    $admin->passkeys()->create([
        'name' => 'Passkey', 'credential_id' => 'dGVzdC1jcmVkZW50aWFs', 'credential' => ['type' => 'public-key'],
    ]);

    $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertJsonPath('methods', ['passkey']);
    $begin = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'passkey'])
        ->assertOk()->assertJsonPath('public_key.userVerification', 'required');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $begin->json('attempt'), 'assertion' => ['type' => 'public-key']])
        ->assertUnprocessable()->assertJsonMissingPath('proof');
});
