<?php

declare(strict_types=1);

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Jobs\RetryAccountMcpOAuthRevocationJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Mcp\McpOAuthStepUpService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Events\McpRefreshTokenReusedEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

function lifecycleProof(string $purpose, string $target): string
{
    $begin = test()->postJson(route('mcp-oauth.step-up.begin'), [
        'purpose' => $purpose, 'target' => $target, 'method' => 'password_and_totp',
    ])->assertOk();
    $session = $begin->getCookie(config('session.cookie'));

    return test()->withCredentials()->withCookie($session->getName(), $session->getValue())
        ->postJson(route('mcp-oauth.step-up.verify'), [
            'attempt' => $begin->json('attempt'), 'password' => 'password', 'code' => '654321',
        ])->assertOk()->json('proof');
}

it('revokes access and refresh tokens across organisations after account security changes', function (string $method, string $route, string $reason, array $parameters): void {
    $user = User::factory()->withTwoFactor()->create();
    $first = lifecycleGrant($user, Organisation::factory()->create());
    $second = lifecycleGrant($user, Organisation::factory()->create());
    $foreign = lifecycleGrant(User::factory()->create(), Organisation::factory()->create());
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $this->call($method, route($route), $parameters)->assertRedirect();

    foreach ([$first, $second] as $grant) {
        expect($grant->fresh()->oauth_revocation_reason)->toBe($reason)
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

it('reports incomplete session cleanup and queues an OAuth retry', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    Bus::fake([RetryAccountMcpOAuthRevocationJob::class]);
    $store = Mockery::mock(AccountGrantStoreContract::class);
    $store->shouldReceive('activeAcrossOrganisationsForUser')->once()->andThrow(new RuntimeException('Store temporarily unavailable'));
    $this->app->instance(GrantStoreContract::class, $store);

    $this->delete(route('sessions.destroy-others'))->assertRedirect(route('sessions.index'));
    $this->get(route('sessions.index'))->assertInertia(fn ($page) => $page
        ->hasFlash('toast', ['type' => 'error', 'message' => 'Browser sessions were revoked. Connected app revocation is incomplete.']));
    Bus::assertDispatched(RetryAccountMcpOAuthRevocationJob::class, fn ($job) => $job->userId === $user->id);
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
    $this->deleteJson($revoke($active))->assertStatus(423);
    expect($active->fresh()->revoked_at)->toBeNull();

    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('secret', '654321')->once()->andReturnTrue();
    $proof = lifecycleProof('mcp-oauth.admin-revoke', $organisation->id.'/'.$active->id);
    $this->deleteJson($revoke($active), headers: ['X-Mcp-OAuth-Step-Up' => $proof])->assertNoContent();
    expect($active->fresh()->oauth_revocation_reason)->toBe('admin_grant');
    expect($protected->fresh()->revoked_at)->toBeNull();
});

it('invalidates administrator-revoked sessions and their connected app tokens with an attributed reason', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->withTwoFactor()->create());
    $user = User::factory()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    DB::table('sessions')->insert(['id' => 'target-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    $url = route('users.sessions.destroy', $user);
    $this->actingAs($admin)->deleteJson($url)->assertForbidden();
    config(['session.driver' => 'database']);
    $this->app->make('session')->forgetDrivers();
    $this->actingAs($admin)->deleteJson($url)->assertStatus(423);

    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('secret', '654321')->once()->andReturnTrue();
    $proof = lifecycleProof('sessions.admin-revoke', $user->public_id);
    $this->deleteJson($url, headers: ['X-Mcp-OAuth-Step-Up' => $proof])->assertNoContent();
    expect(DB::table('sessions')->where('id', 'target-session')->exists())->toBeFalse()
        ->and($grant->fresh()->oauth_revocation_reason)->toBe('sessions_revoked')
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
    $this->postJson(route('mcp-oauth.step-up.begin'), [
        'purpose' => 'mcp-oauth.admin-revoke',
        'target' => $other->id.'/'.$otherGrant->id,
        'method' => 'password_and_totp',
    ])->assertForbidden();

    $this->deleteJson($revoke($ownGrant))->assertStatus(423);
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('secret', '654321')->once()->andReturnTrue();
    $proof = lifecycleProof('mcp-oauth.admin-revoke', $owned->id.'/'.$ownGrant->id);
    $this->deleteJson($revoke($ownGrant), headers: ['X-Mcp-OAuth-Step-Up' => $proof])->assertNoContent();
    expect($ownGrant->fresh()->oauth_revocation_reason)->toBe('admin_grant')
        ->and($otherGrant->fresh()->revoked_at)->toBeNull();
});

it('expires step-up proofs after a password change or reset while preserving existing grants', function (bool $isReset): void {
    $user = User::factory()->withTwoFactor()->create();
    $grant = lifecycleGrant($user, Organisation::factory()->create());
    $target = Str::random(40);
    $this->actingAs($user)->withSession(['authToken' => $target]);
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('secret', '654321')->once()->andReturnTrue();
    $proof = lifecycleProof('mcp-oauth.approve', $target);
    $request = request();

    $password = ['password' => 'new-password-phrase', 'password_confirmation' => 'new-password-phrase'];
    if ($isReset) {
        app(ResetUserPassword::class)->reset($user, $password);
    } else {
        $this->put(route('user-password.update'), [...$password, 'current_password' => 'password'])->assertSessionHasNoErrors();
    }

    $request->headers->set('X-Mcp-OAuth-Step-Up', $proof);
    expect(fn () => app(McpOAuthStepUpService::class)->ensureConfirmed($request, $user, 'mcp-oauth.approve', $target))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(423));
    expect($grant->fresh()->revoked_at)->toBeNull()
        ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $grant->id)->value('revoked'))->toBeFalse();
})->with(['change' => [false], 'reset' => [true]]);

it('refuses stale, replayed, impersonated and wrong-session step-up proofs', function (): void {
    $user = User::factory()->withTwoFactor()->create();
    $target = Str::random(40);
    $this->actingAs($user)->withSession(['authToken' => $target]);
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('secret', '654321')->twice()->andReturnTrue();
    $proof = lifecycleProof('mcp-oauth.approve', $target);
    $request = request();
    $request->headers->set('X-Mcp-OAuth-Step-Up', $proof);
    $stepUp = app(McpOAuthStepUpService::class);
    $assertStatus = function (int $status, string $action = 'mcp-oauth.approve') use ($stepUp, $request, $user, $target): void {
        try {
            $stepUp->ensureConfirmed($request, $user, $action, $target);
            test()->fail('An ineligible proof was accepted.');
        } catch (HttpException $error) {
            expect($error->getStatusCode())->toBe($status);
        }
    };

    $assertStatus(423, 'mcp-oauth.admin-revoke');
    $sessionId = $request->session()->getId();
    $request->session()->setId(Str::random(40));
    $assertStatus(423);
    $request->session()->setId($sessionId);
    $request->session()->put('impersonated_by', 1);
    $assertStatus(403);
    $this->postJson(route('mcp-oauth.step-up.begin'), ['purpose' => 'mcp-oauth.approve', 'target' => $target])->assertForbidden();
    request()->session()->forget('impersonated_by');
    $request->session()->forget('impersonated_by');
    $stepUp->ensureConfirmed($request, $user, 'mcp-oauth.approve', $target);
    $assertStatus(423);

    request()->session()->save();
    $next = lifecycleProof('mcp-oauth.approve', $target);
    $request = request();
    $request->headers->set('X-Mcp-OAuth-Step-Up', $next);
    $this->travel(5)->minutes();
    expect(fn () => $stepUp->ensureConfirmed($request, $user, 'mcp-oauth.approve', $target))
        ->toThrow(HttpException::class);
});

it('only offers enrolled strong confirmation methods and requests passkey user verification', function (): void {
    $user = User::factory()->create();
    $target = Str::random(40);
    $context = ['purpose' => 'mcp-oauth.approve', 'target' => $target, 'can_use_passkey' => true];
    $this->actingAs($user)->withSession(['authToken' => $target]);
    $this->postJson(route('mcp-oauth.step-up.begin'), $context)->assertJsonPath('methods', []);
    $this->postJson(route('mcp-oauth.step-up.begin'), [...$context, 'method' => 'password'])->assertUnprocessable();
    $user->passkeys()->create([
        'name' => 'Passkey', 'credential_id' => 'dGVzdC1jcmVkZW50aWFs', 'credential' => ['type' => 'public-key'],
    ]);

    $this->postJson(route('mcp-oauth.step-up.begin'), $context)->assertJsonPath('methods', ['passkey']);
    $begin = $this->postJson(route('mcp-oauth.step-up.begin'), [...$context, 'method' => 'passkey'])
        ->assertOk()->assertJsonPath('public_key.userVerification', 'required');
    $session = $begin->getCookie(config('session.cookie'));
    $this->withCredentials()->withCookie($session->getName(), $session->getValue())
        ->postJson(route('mcp-oauth.step-up.verify'), [
            'attempt' => $begin->json('attempt'),
            'assertion' => ['type' => 'public-key'],
        ])->assertUnprocessable()->assertJsonMissingPath('proof');
});
