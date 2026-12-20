<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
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
    $test->assertAuthenticatedAs($user);

    return $codes;
}

it('restores an authenticator app after a recovery-code sign-in and keeps sensitive actions closed until then', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $oldCodes = signInWithSavedRecoveryCode($this, $user);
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

    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
    $restored = $this->postJson($complete, ['code' => $code])->assertOk()->assertJsonCount(8, 'recovery_codes');

    expect($restored->json('recovery_codes'))->toBe($user->fresh()->recoveryCodes())
        ->and(array_intersect($oldCodes, $user->fresh()->recoveryCodes()))->toBe([])
        ->and(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);
    Notification::assertSentTo($user, AccountConfirmationChangedNotification::class);

    // The restored browser is an ordinary one again: recovery is closed and confirmation works.
    $this->signInForConfirmation($user->fresh());
    $this->postJson($complete, ['code' => $code])->assertForbidden();
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertOk()->assertJsonPath('methods', ['totp', 'password']);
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
