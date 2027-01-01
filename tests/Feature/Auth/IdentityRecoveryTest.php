<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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

require_once __DIR__.'/../../Support/web-push-helpers.php';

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
        ->and($grant->fresh()->revoked_by)->toBe($user->id)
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

it('revokes personal keys and ends other browser sessions when a saved recovery code authorizes a replacement passkey', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Lost passkey', 'credential_id' => 'lost-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $person = Principal::factory()->for($user)->create();
    $key = ApiKey::factory()->create(['owner_principal_id' => $person->id]);
    $grant = ApiKey::factory()->create([
        'owner_principal_id' => $person->id,
        'created_by' => $user->id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => (string) Str::uuid(),
    ]);
    $this->signInForConfirmation($user);
    $otherSession = session()->getId();
    $this->get(route('profile.edit'))->assertOk();
    $this->assertDatabaseHas('sessions', ['id' => $otherSession, 'user_id' => $user->id]);
    session()->migrate();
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
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($grant->fresh()->oauth_revocation_reason)->toBe('two_factor_reset')
        ->and($grant->fresh()->revoked_by)->toBe($user->id);
    $this->get(route('profile.edit'))->assertOk();
    $this->assertDatabaseMissing('sessions', ['id' => $otherSession]);

    Auth::forgetGuards();
    session()->flush();
    $this->withCookie(config()->string('session.cookie'), $otherSession)
        ->getJson(route('profile.edit'))->assertUnauthorized();
});

it('keeps the active authenticator until the replacement proves its code', function (): void {
    Notification::fake();
    $this->freezeSecond();
    config(['session.driver' => 'database']);
    $user = User::factory()->withTwoFactor()->create();
    $this->signInForConfirmation($user);
    $currentBrowser = session()->getId();
    $previousVersion = $user->browser_session_version;
    $phone = registeredPhone($user);
    DB::table('sessions')->insert([
        'id' => 'other-replacement-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $url = route('two-factor.enable');
    $payload = ['force' => true];
    $context = $this->postJson($url, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    $user->refresh();
    $previousSecret = $user->two_factor_secret;
    $previousCodes = $user->recoveryCodes();
    $previousCode = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($previousSecret));

    $this->post($url, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();

    $cover = 'two_factor_setup_confirmation:'.hash_hmac('sha256', $user->id.'|'.$currentBrowser, Crypt::getKey());
    expect(Cache::has($cover))->toBeTrue();
    $replacement = $this->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secretKey');
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
    $confirm = route('two-factor.confirm');
    $replacementCode = (new Google2FA)->getCurrentOtp($replacement);
    $this->postJson($confirm, ['code' => $previousCode === $replacementCode ? 'invalid' : $previousCode])->assertUnprocessable();

    expect($user->refresh()->two_factor_secret)->toBe($previousSecret)
        ->and($user->recoveryCodes())->toBe($previousCodes)
        ->and($user->browser_session_version)->toBe($previousVersion);
    $this->assertModelExists($phone);
    $this->assertDatabaseHas('sessions', ['id' => 'other-replacement-browser']);
    $this->assertDatabaseMissing(Activity::class, ['event' => 'two_factor.replaced', 'subject_id' => $user->id]);
    Notification::assertNothingSent();

    $confirmed = $this->postJson($confirm, ['code' => $replacementCode])->assertOk();

    expect(Fortify::currentEncrypter()->decrypt($user->refresh()->two_factor_secret))->toBe($replacement)
        ->and($user->recoveryCodes())->not->toBe($previousCodes)
        ->and($user->browser_session_version)->not->toBe($previousVersion)
        ->and(Cache::has($cover))->toBeFalse();
    $confirmed->assertSessionHas(EnsureActiveBrowserSessionMiddleware::VERSION, $user->browser_session_version);
    $this->assertDatabaseHas('sessions', ['id' => $currentBrowser, 'user_id' => $user->id]);
    $this->assertDatabaseMissing('sessions', ['id' => 'other-replacement-browser']);
    $this->assertDatabaseMissing(WebPushSubscription::class, ['id' => $phone->id]);
    $this->assertDatabaseHas(Activity::class, ['event' => 'two_factor.replaced', 'subject_id' => $user->id]);
    $this->assertDatabaseMissing(Activity::class, ['event' => 'two_factor.enabled', 'subject_id' => $user->id]);
    $this->get(route('profile.edit'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    Notification::assertSentOnDemandOnce(AccountConfirmationChangedNotification::class);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
});

it('uses only the active authenticator at two-factor sign-in', function (bool $hasConfirmedReplacement): void {
    $this->freezeSecond();
    $user = User::factory()->withTwoFactor()->create();
    $this->signInForConfirmation($user);

    $enable = route('two-factor.enable');
    $payload = ['force' => true];
    $context = $this->postJson($enable, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    $oldSecret = Fortify::currentEncrypter()->decrypt($user->refresh()->two_factor_secret);
    $this->post($enable, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();
    $newSecret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');

    $engine = new Google2FA;
    $step = intdiv(now()->getTimestamp(), $engine->getKeyRegeneration());
    if ($hasConfirmedReplacement) {
        $this->postJson(route('two-factor.confirm'), ['code' => $engine->oathTotp($newSecret, $step)])->assertOk();
    }

    auth()->guard('web')->forgetUser();
    $this->flushSession();
    session()->migrate();
    $this->withCookie(config()->string('session.cookie'), session()->getId());
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->withCookie(config()->string('session.cookie'), session()->getId());

    // Both sign-in codes come from the next step so neither was used to authorize or confirm setup.
    $oldCode = $engine->oathTotp($oldSecret, $step + 1);
    $newCode = $engine->oathTotp($newSecret, $step + 1);
    $signIn = route('two-factor.login.store');
    $this->postJson($signIn, ['code' => $hasConfirmedReplacement ? $oldCode : $newCode])->assertUnprocessable();
    $this->assertGuest();
    $this->post($signIn, ['code' => $hasConfirmedReplacement ? $newCode : $oldCode])->assertRedirect();
    $this->assertAuthenticatedAs($user);
})->with(['pending' => false, 'confirmed' => true]);

it('consumes the authenticator verification code for password-and-authenticator confirmation', function (string $flow): void {
    $this->freezeSecond();
    $isReplacing = $flow === 'replacement';
    $user = ($isReplacing ? User::factory()->withTwoFactor() : User::factory())->create();
    $this->signInForConfirmation($user);

    $enable = route('two-factor.enable');
    $payload = ['force' => $isReplacing];
    $context = $this->postJson($enable, $payload)->assertStatus(423)->json('context');
    $proof = ($isReplacing ? $this->identityProofWithAuthenticator($context, $user) : $this->identityProof($context))['proof'];
    $this->post($enable, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $confirm = route('two-factor.confirm');
    $engine = new Google2FA;
    $step = intdiv(now()->getTimestamp(), $engine->getKeyRegeneration());
    $code = $engine->oathTotp($secret, $step);
    $headers = [];

    if ($flow === 'fresh proof') {
        Cache::forget('two_factor_setup_confirmation:'.hash_hmac('sha256', $user->id.'|'.session()->getId(), Crypt::getKey()));
        $context = $this->postJson($confirm, ['code' => $code])->assertStatus(423)->json('context');
        $headers[RequireIdentityConfirmationMiddleware::PROOF] = $this->identityProof($context)['proof'];
    }
    $this->postJson($confirm, ['code' => $code], $headers)->assertOk();

    $context = $this->putJson(route('user-password.update'))->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])
        ->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'code' => $code])
        ->assertUnprocessable()->assertJsonPath('code', 'step_up_verification_failed');
    $this->assertDatabaseHas(Activity::class, [
        'event' => 'identity_confirmation', 'subject_id' => $user->id, 'properties->outcome' => 'verify.otp_replay',
    ]);
    $this->identityProof($context, 'password_and_totp', ['password' => 'password', 'code' => $engine->oathTotp($secret, $step + 1)]);
})->with(['first enrollment' => 'first enrollment', 'fresh proof' => 'fresh proof', 'replacement' => 'replacement']);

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
