<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

beforeEach(function (): void {
    $this->withoutAutomaticIdentityConfirmation();
});

/** @return list<string> the saved codes, the first of which the sign-in consumed */
function signInWithSavedRecoveryCode(TestCase $test, User $user): array
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    app(GenerateNewRecoveryCodes::class)($user);
    $codes = array_values($user->refresh()->recoveryCodes());

    $test->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $test->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])
        ->assertRedirect(route('identity-confirmation.recover-passkey', absolute: false));
    $test->withCredentials()->withCookie(config()->string('session.cookie'), session()->getId());
    $test->assertAuthenticatedAs($user);

    return $codes;
}

it('restores an authenticator app after a recovery-code sign-in and keeps sensitive actions closed until then', function (): void {
    $this->freezeSecond();
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['remember_token' => 'old-remember-token']);
    $oldCodes = signInWithSavedRecoveryCode($this, $user);
    $person = Principal::factory()->for($user)->create();
    $agent = Principal::factory()->agent()->create(['organisation_id' => $person->organisation_id, 'owner_principal_id' => $person->id]);
    $organisationOwner = Principal::factory()->create(['organisation_id' => $person->organisation_id]);
    $organisationService = Principal::factory()->service()->create(['organisation_id' => $person->organisation_id, 'owner_principal_id' => $organisationOwner->id]);
    $personalKey = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $agentKey = ApiKey::factory()->create(['owner_principal_id' => $agent->id, 'created_by' => $user->id]);
    $organisationKey = ApiKey::factory()->create(['owner_principal_id' => $organisationService->id, 'created_by' => $user->id]);
    $grant = ApiKey::factory()->create([
        'owner_principal_id' => $person->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => (string) Str::uuid(),
    ]);
    $oldSessionVersion = $user->browser_session_version;
    DB::table('sessions')->insert([
        'id' => 'other-recovery-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
    ]);
    Notification::fake();

    expect($user->fresh()->recoveryCodes())->not->toContain($oldCodes[0]);
    $this->get(route('identity-confirmation.recover-passkey'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('canRestoreTotp', true)->where('canOpenSecurity', false));
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();
    $this->patchJson(route('profile.update'), ['email' => 'other@example.test'])->assertStatus(423);

    $complete = route('identity-confirmation.complete-recovered-totp');
    $secret = $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertOk()->json('secret_key');
    $this->postJson($complete, ['code' => '000000'])->assertUnprocessable();
    expect(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe('JBSWY3DPEHPK3PXP');
    expect($personalKey->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseMissing(Activity::class, ['event' => 'revoked', 'subject_id' => $personalKey->id]);
    Notification::assertNothingSent();
    $this->assertDatabaseHas('sessions', ['id' => 'other-recovery-browser']);

    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
    $restored = $this->postJson($complete, ['code' => $code])->assertOk()->assertJsonCount(8, 'recovery_codes');

    expect($restored->json('recovery_codes'))->toBe($user->fresh()->recoveryCodes())
        ->and(array_intersect($oldCodes, $user->fresh()->recoveryCodes()))->toBe([])
        ->and(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
    expect($personalKey->fresh()->revocation_reason)->toBe('security')
        ->and($personalKey->fresh()->revoked_at)->not->toBeNull()
        ->and($grant->fresh()->oauth_revocation_reason)->toBe('two_factor_reset')
        ->and($agentKey->fresh()->revoked_at)->toBeNull()
        ->and($organisationKey->fresh()->revoked_at)->toBeNull();
    $entry = Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $personalKey->id)->sole();
    expect($entry->properties->get('reason'))->toBe('account_recovered');
    $this->assertDatabaseMissing('sessions', ['id' => 'other-recovery-browser']);
    $user->refresh();
    expect($user->browser_session_version)->not->toBe($oldSessionVersion)
        ->and($user->remember_token)->not->toBe('old-remember-token');
    $restored->assertSessionHas(EnsureActiveBrowserSessionMiddleware::VERSION, $user->browser_session_version);

    // The restored browser is an ordinary one again: recovery is closed and confirmation works.
    $this->withCookie(config()->string('session.cookie'), session()->getId());
    $this->get(route('profile.edit'))->assertOk();
    $this->postJson($complete, ['code' => $code])->assertForbidden();
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertOk()->assertJsonPath('methods', ['totp', 'password']);
});

it('does not send factor-change notices to an unverified address', function (): void {
    Notification::fake();
    $user = User::factory()->unverified()->create();

    app(GenerateNewRecoveryCodes::class)($user);

    Notification::assertNothingSent();
});

it('requires a verified email before enrolling or restoring a factor', function (): void {
    $user = User::factory()->unverified()->create();
    $this->signInForConfirmation($user);

    foreach (['two-factor.enable', 'two-factor.confirm', 'passkey.store', 'identity-confirmation.begin-recovered-totp'] as $route) {
        $this->postJson(route($route))->assertForbidden();
    }
});

it('requires a verified email on the passkey recovery page and endpoints', function (): void {
    $user = User::factory()->unverified()->create();
    $user->passkeys()->create(['name' => 'Enrolled passkey', 'credential_id' => 'enrolled-passkey', 'credential' => []]);
    signInWithSavedRecoveryCode($this, $user);

    foreach (['recover-passkey', 'recovery-options', 'begin-recovered-passkey'] as $name) {
        $this->getJson(route("identity-confirmation.{$name}"))->assertForbidden()
            ->assertJsonPath('message', 'Your email address is not verified.');
    }
    $this->postJson(route('identity-confirmation.complete-recovered-passkey'))->assertForbidden()
        ->assertJsonPath('message', 'Your email address is not verified.');
});

it('revokes personal keys when a saved recovery code authorizes a replacement passkey', function (): void {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Lost passkey', 'credential_id' => 'lost-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $person = Principal::factory()->for($user)->create();
    $key = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $this->signInForConfirmation($user);

    // The test supplies a successful WebAuthn registration without requiring a physical authenticator.
    $this->app->bind(PasskeyRegistrationRequest::class, fn () => new class extends PasskeyRegistrationRequest
    {
        protected function passedValidation(): void
        {
            $this->publicKeyCredential = Mockery::mock(PublicKeyCredential::class);
        }
    });
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(function (User $account): Passkey {
        $passkey = $account->passkeys()->create(['name' => 'Replacement', 'credential_id' => 'replacement-passkey', 'credential' => []]);
        PasskeyRegistered::dispatch($account, $passkey);

        return $passkey;
    });

    $this->getJson(route('identity-confirmation.recovery-options'))->assertOk();
    $url = route('passkey.store');
    $payload = [
        'name' => 'Replacement',
        'replace_lost_passkey' => true,
        'credential' => ['id' => 'replacement', 'rawId' => 'replacement', 'type' => 'public-key', 'response' => ['test' => true]],
    ];
    $context = $this->postJson($url, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProof($context, 'recovery_code', ['code' => $user->refresh()->recoveryCodes()[0]])['proof'];
    $this->postJson($url, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertOk();

    expect($key->fresh()->revocation_reason)->toBe('security')
        ->and($key->fresh()->revoked_at)->not->toBeNull();
    $this->get(route('profile.edit'))->assertOk();
});

it('keeps the active authenticator until the replacement proves its code', function (): void {
    Notification::fake();
    $this->freezeSecond();
    $user = User::factory()->withTwoFactor()->create();
    $this->signInForConfirmation($user);

    $url = route('two-factor.enable');
    $payload = ['force' => true];
    $context = $this->postJson($url, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    $user->refresh();
    $previousSecret = $user->two_factor_secret;
    $previousCodes = $user->recoveryCodes();
    $previousCode = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($previousSecret));

    $this->post($url, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();

    $replacement = $this->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secretKey');
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
    $confirm = route('two-factor.confirm');
    $replacementCode = (new Google2FA)->getCurrentOtp($replacement);
    $this->postJson($confirm, ['code' => $previousCode === $replacementCode ? 'invalid' : $previousCode])->assertUnprocessable();

    expect($user->refresh()->two_factor_secret)->toBe($previousSecret)
        ->and($user->recoveryCodes())->toBe($previousCodes);
    Notification::assertNothingSent();

    $this->postJson($confirm, ['code' => $replacementCode])->assertOk();

    expect(Fortify::currentEncrypter()->decrypt($user->refresh()->two_factor_secret))->toBe($replacement)
        ->and($user->recoveryCodes())->not->toBe($previousCodes);
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    Notification::assertSentOnDemandOnce(AccountConfirmationChangedNotification::class);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
});

it('keeps the replacement bound to its starting browser and confirmation expiry', function (): void {
    Notification::fake();
    $user = User::factory()->withTwoFactor()->create();
    $this->signInForConfirmation($user);

    $url = route('two-factor.enable');
    $payload = ['force' => true];
    $context = $this->postJson($url, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    $previousSecret = $user->fresh()->two_factor_secret;

    $this->post($url, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();
    $keyUrl = route('two-factor.secret-key');
    $replacement = $this->getJson($keyUrl)->assertOk()->json('secretKey');
    $originalBrowser = session()->getId();
    session()->migrate();
    $this->withCookie(config()->string('session.cookie'), session()->getId());
    $this->getJson($keyUrl)->assertStatus(423);
    $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($replacement)])->assertStatus(423);

    $this->withCookie(config()->string('session.cookie'), $originalBrowser);
    $this->travel(5)->minutes();
    $this->getJson($keyUrl)->assertStatus(423);
    $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($replacement)])->assertStatus(423);
    expect($user->refresh()->two_factor_secret)->toBe($previousSecret);
    Notification::assertNothingSent();
});

it('refuses factor restoration from an ordinary sign-in and after the account factors changed', function (): void {
    $this->signInForConfirmation(User::factory()->create());
    $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertForbidden();
    $this->getJson(route('identity-confirmation.begin-recovered-passkey'))->assertForbidden();

    auth()->guard('web')->logout();
    $this->flushSession();
    $user = User::factory()->create();
    signInWithSavedRecoveryCode($this, $user);
    app(GenerateNewRecoveryCodes::class)($user->fresh());

    $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertForbidden();
    $this->getJson(route('identity-confirmation.begin-recovered-passkey'))->assertForbidden();
});
