<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Fortify;
use Pest\Browser\Support\Selector;
use PragmaRX\Google2FA\Google2FA;

/** Complete the shared password prompt, on its own page or over a submitted draft. */
function confirmBrowserIdentity(mixed $page, bool $isDialog = true, string $value = 'password'): mixed
{
    $page->script(<<<'JS'
        () => {
            if (window.__dbg) { return; }
            window.__dbg = [];
            const t0 = performance.now();
            let last = '';
            const origFetch = window.fetch;
            window.fetch = (...a) => { const u = typeof a[0] === 'string' ? a[0] : a[0].url; return origFetch(...a).then((r) => { window.__dbg.push([Math.round(performance.now() - t0), 'fetch', new URL(u, location.href).pathname, r.status]); return r; }); };
            const open = XMLHttpRequest.prototype.open;
            XMLHttpRequest.prototype.open = function (m, u, ...o) { this.addEventListener('loadend', () => window.__dbg.push([Math.round(performance.now() - t0), 'xhr', m, new URL(u, location.href).pathname, this.status])); return open.call(this, m, u, ...o); };
            setInterval(() => {
                const now = JSON.stringify([...document.querySelectorAll('[role="alertdialog"],[role="dialog"]')].map((d) => [d.getAttribute('role'), d.getAttribute('data-state'), [...d.querySelectorAll('input')].map((i) => [i.id, i.autocomplete, i.value.length]), d.innerText.slice(0, 80)]));
                if (now !== last) { last = now; window.__dbg.push([Math.round(performance.now() - t0), now]); }
            }, 25);
        }
        JS);
    try {
        return confirmBrowserIdentityInner($page, $isDialog, $value);
    } catch (Throwable $exception) {
        throw new RuntimeException('DBG708 '.json_encode($page->script('() => window.__dbg')), 0, $exception);
    }
}

function confirmBrowserIdentityInner(mixed $page, bool $isDialog = true, string $value = 'password'): mixed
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
