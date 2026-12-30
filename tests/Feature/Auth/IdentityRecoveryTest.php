<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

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
    $this->assertDatabaseHas('sessions', ['id' => 'other-recovery-browser']);

    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
    $restored = $this->postJson($complete, ['code' => $code])->assertOk()->assertJsonCount(8, 'recovery_codes');

    expect($restored->json('recovery_codes'))->toBe($user->fresh()->recoveryCodes())
        ->and(array_intersect($oldCodes, $user->fresh()->recoveryCodes()))->toBe([])
        ->and(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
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

it('notifies the verified address when Fortify replaces a confirmed authenticator in place', function (): void {
    Notification::fake();
    $user = User::factory()->withTwoFactor()->create();
    $this->signInForConfirmation($user);

    $url = route('two-factor.enable');
    $payload = ['force' => true];
    $context = $this->postJson($url, $payload)->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    $previousSecret = $user->fresh()->two_factor_secret;

    $this->post($url, $payload, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();

    expect($user->refresh()->two_factor_secret)->not->toBe($previousSecret);
    Notification::assertSentOnDemandOnce(AccountConfirmationChangedNotification::class);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class,
        static fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $user->email);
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
