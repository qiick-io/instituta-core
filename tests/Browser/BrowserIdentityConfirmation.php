<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Fortify;
use Pest\Browser\Support\Selector;
use PragmaRX\Google2FA\Google2FA;

/** Complete the shared password prompt, on its own page or over a submitted draft. */
function confirmBrowserIdentity(mixed $page, bool $isDialog = true, string $value = 'password'): mixed
{
    $passwordInput = 'input[autocomplete="current-password"]';
    $form = ($isDialog ? '[role="alertdialog"] ' : '').'form:has('.$passwordInput.')';
    $password = $form.' '.$passwordInput;
    $page->assertVisible($password);
    $id = $page->page()->locator($password)->getAttribute('id');
    expect($id)->not->toBeNull();
    $currentPrompt = '[id="'.addcslashes($id, '"\\').'"]';
    try { // DBG708
        $page->fill($currentPrompt, $value)
            ->click('form:has('.$currentPrompt.') button[type="submit"]');
    } catch (Throwable $exception) {
        throw new RuntimeException('DBG708 '.json_encode(dbg708($page)), 0, $exception);
    }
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
    return $page
        ->click(Selector::getByRoleSelector('button', ['name' => 'Use another method', 'exact' => true]))
        ->click(Selector::getByRoleSelector('button', ['name' => 'Current password', 'exact' => true]));
}

/** Gives the account a real authenticator secret and returns the code that is valid right now. */
function browserAuthenticatorCode(User $user): string
{
    $secret = 'JBSWY3DPEHPK3PXP';
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
}

function dbg708(mixed $page): mixed
{
    return $page->script(<<<'JS'
        () => {
            const button = document.querySelector('[role="alertdialog"] button[type="submit"]');
            const box = button?.getBoundingClientRect();
            const top = box ? document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2) : null;
            return {
                viewport: [innerWidth, innerHeight],
                dialogs: [...document.querySelectorAll('[role="dialog"],[role="alertdialog"]')].map((d) => [d.getAttribute('role'), getComputedStyle(d).pointerEvents, d.innerText.slice(0, 300)]),
                button: button ? [button.disabled, button.outerHTML.slice(0, 200)] : null,
                top: top ? top.outerHTML.slice(0, 300) : null,
                bodyPointer: getComputedStyle(document.body).pointerEvents,
                text: document.body.innerText.slice(-700),
            };
        }
        JS);
}
