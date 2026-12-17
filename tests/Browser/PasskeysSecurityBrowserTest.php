<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Features;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('shows the passkeys empty state once in light and dark', function (string $scheme): void {
    $this->skipUnlessFortifyHas(Features::passkeys());

    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user);

    $pending = visit(route('security.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    confirmBrowserIdentity($page, isDialog: false)->assertSee('Passkeys')
        ->assertSee('No passkeys yet')
        ->assertSee('Add passkey')
        ->assertSee('Passkey name')
        ->assertPresent('[data-test="passkeys-section"]')
        ->assertPresent('[data-test="passkey-name-input"]')
        ->assertPresent('[data-test="add-passkey-button"]')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', '   ')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', 'Laptop')
        ->assertEnabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', '')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->assertDontSee('Register passkey')
        ->assertNoJavaScriptErrors();

    $isDarkClass = $page->script(
        "() => document.documentElement.classList.contains('dark')",
    );
    expect($isDarkClass)->toBe($scheme === 'dark');

    $descriptionCount = $page->script(<<<'JS'
        () => {
            const section = document.querySelector('[data-test="passkeys-section"]');
            if (!section) {
                return -1;
            }

            const needle = 'Manage your passkeys for passwordless sign-in.';
            return Array.from(section.querySelectorAll('p, h2')).filter(
                (node) => (node.textContent ?? '').includes(needle),
            ).length;
        }
    JS);

    expect($descriptionCount)->toBe(1);
})->with(['light', 'dark']);

it('cancels passkey deletion without removing the credential in light and dark', function (string $scheme): void {
    $this->skipUnlessFortifyHas(Features::passkeys());

    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();
    $user->passkeys()->create([
        'name' => 'Browser Test Key',
        'credential_id' => 'cred-browser-'.uniqid(),
        'credential' => [
            'publicKeyCredentialId' => 'cred-browser',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
        ],
    ]);

    $this->actingAs($user);

    $pending = visit(route('security.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    confirmBrowserIdentity(chooseBrowserPassword($page), isDialog: false)->assertSee('Browser Test Key')
        ->assertPresent('[data-test="delete-passkey-button"]')
        ->click('[data-test="delete-passkey-button"]')
        ->assertPresent('[role="alertdialog"]')
        ->assertSee('Remove the "Browser Test Key" passkey?')
        ->click('[role="alertdialog"] button:has-text("Cancel")')
        ->assertMissing('[role="alertdialog"]')
        ->assertSee('Browser Test Key')
        ->assertNoJavaScriptErrors();

    expect($user->fresh()->passkeys()->count())->toBe(1);
})->with(['light', 'dark']);
