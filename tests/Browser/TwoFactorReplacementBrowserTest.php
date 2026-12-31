<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('opens and completes authenticator replacement from Security', function (string $appearance): void {
    $user = User::factory()->withTwoFactor()->create();
    $code = browserAuthenticatorCode($user);
    $previousSecret = $user->two_factor_secret;
    $this->actingAs($user);

    $pending = visit(route('security.edit', absolute: false));
    $page = $appearance === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    confirmBrowserIdentity(chooseBrowserPassword($page), isDialog: false)
        ->click('button:has-text("Replace authenticator app")');

    confirmBrowserIdentityStrongly($page, $code)
        ->assertVisible('#two-factor-setup-key')
        ->assertSee('Your current authenticator works until you verify the new one.');
    expect($user->fresh()->two_factor_secret)->toBe($previousSecret);

    $secret = $page->script('() => document.querySelector("#two-factor-setup-key").value');
    $page->click('[role="dialog"] button:has-text("Continue")')
        ->fill('#otp', (new Google2FA)->getCurrentOtp($secret))
        ->click('[role="dialog"] button:has-text("Confirm")')
        ->assertMissing('[role="dialog"]')
        ->assertNoJavaScriptErrors();

    expect(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);
})->with(['light', 'dark']);
