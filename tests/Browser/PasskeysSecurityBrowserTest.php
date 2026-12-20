<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;
use Spatie\Activitylog\Models\Activity;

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

it('shows why the server refused to remove a passkey', function (): void {
    $this->skipUnlessFortifyHas(Features::passkeys());
    $user = User::factory()->create();
    $code = browserAuthenticatorCode($user);
    $user->passkeys()->create(['name' => 'Only Key', 'credential_id' => 'cred-only-'.uniqid(), 'credential' => ['publicKeyCredentialId' => 'cred-only']]);
    // The headless browser cannot confirm with a passkey, so the refusal of a passwordless account is reproduced.
    app()->bind(DeletePasskey::class, fn () => new class extends DeletePasskey
    {
        public function __invoke(Authenticatable $user, Passkey $passkey): void
        {
            throw ValidationException::withMessages(['passkey' => 'This passkey is the only way to sign in. Add another passkey or set a password first.']);
        }
    });
    $this->actingAs($user);

    $page = visit(route('security.edit', absolute: false));
    confirmBrowserIdentity(chooseBrowserPassword($page), isDialog: false)
        ->click('[data-test="delete-passkey-button"]')
        ->click('[data-test="confirm-destructive"]')
        ->click('[role="alertdialog"] button:has-text("Use another method")')
        ->click('[role="alertdialog"] button:has-text("Password and authenticator code")');
    confirmBrowserIdentityStrongly($page, $code)
        ->waitForText('This passkey is the only way to sign in.')
        ->assertSee('Only Key')
        ->assertNoJavaScriptErrors();

    expect($user->passkeys()->count())->toBe(1);
});

it('downloads the personal data export after confirming on the confirmation page', function (): void {
    $this->actingAs(User::factory()->create());
    $exported = fn (): bool => Activity::query()->where('event', 'personal_data.exported')->exists();

    // The link is a native navigation: the server sends it to the confirmation page first.
    $page = visit(route('profile.edit', absolute: false));
    $page->click('[data-test="export-personal-data-button"]');
    confirmBrowserIdentity($page, isDialog: false);

    // Back on the profile page the browser saves the file and stays where it is.
    $page->waitForText('Download my data')->assertPathIs(route('profile.edit', absolute: false));
    for ($attempt = 0; $attempt < 50 && ! $exported(); $attempt++) {
        usleep(100_000);
    }

    expect($exported())->toBeTrue();
    $page->assertPathIs(route('profile.edit', absolute: false))->assertNoJavaScriptErrors();
});
