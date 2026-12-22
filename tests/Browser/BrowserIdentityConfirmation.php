<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

/** Complete the shared password prompt, on its own page or over a submitted draft. */
function confirmBrowserIdentity(mixed $page, bool $isDialog = true, string $value = 'password'): mixed
{
    $passwordInput = 'input[autocomplete="current-password"]';
    $form = ($isDialog ? '[role="alertdialog"] ' : '').'form:has('.$passwordInput.')';
    $password = $form.' '.$passwordInput;
    $attempts = 0;
    do {
        $page->assertVisible($password);
        $id = $page->page()->locator($password)->getAttribute('id');
        expect($id)->not->toBeNull();
        $currentPrompt = '[id="'.addcslashes($id, '"\\').'"]';
        try {
            $page->fill($currentPrompt, $value)
                ->click('form:has('.$currentPrompt.') button[type="submit"]');
            $isSubmitted = true;
        } catch (Throwable $exception) {
            // A page swap that finishes after the prompt opened mounts the dialog again: use the new one.
            $isSubmitted = false;
            if (++$attempts > 2 || $page->page()->locator($currentPrompt)->count() > 0) {
                throw $exception;
            }
        }
    } while (! $isSubmitted);
    $page->page()->locator($currentPrompt)->waitFor(['state' => 'detached']);

    return $page;
}

function confirmBrowserTwoFactorSetup(mixed $page): mixed
{
    confirmBrowserIdentity($page); // Enable the pending enrollment.
    confirmBrowserIdentity($page); // Read its QR code.

    return confirmBrowserIdentity($page); // Read its manual setup key.
}

function chooseBrowserPassword(mixed $page): mixed
{
    $passwordInput = 'input[autocomplete="current-password"]';
    $passwordChoice = 'text=Enter the password for this account.';

    $page->page()->locator($passwordInput.', [role="radio"]')->first()->waitFor();

    if ($page->page()->locator($passwordInput)->count() === 0) {
        $page->click($passwordChoice);
    }

    return $page->assertVisible($passwordInput);
}

/**
 * Confirm with the password and an authenticator code, for actions that refuse the password alone.
 * The account needs its secret before the page asks which methods it may offer.
 */
function confirmBrowserIdentityStrongly(mixed $page, string $code): mixed
{
    $codeInput = '[role="alertdialog"] input[autocomplete="one-time-code"]';
    $page->assertVisible($codeInput)
        ->fill('[role="alertdialog"] input[type="password"]', 'password')
        ->fill($codeInput, $code)
        ->click('[role="alertdialog"] form:has(input[autocomplete="one-time-code"]) button[type="submit"]');
    $page->page()->locator($codeInput)->waitFor(['state' => 'detached']);

    return $page;
}

/** Gives the account a real authenticator secret and returns the code that is valid right now, or a later one. */
function browserAuthenticatorCode(User $user, int $stepsAhead = 0): string
{
    $secret = 'JBSWY3DPEHPK3PXP';
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) + $stepsAhead);
}
