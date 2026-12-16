<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Features;

it('shows the passkeys empty state once in light and dark', function (string $scheme): void {
    $this->skipUnlessFortifyHas(Features::passkeys());

    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $pending = visit(route('security.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Passkeys')
        ->assertSee('Manage your passkeys for passwordless sign-in.')
        ->assertSee('No passkeys yet')
        ->assertSee('Add passkey')
        ->assertSee('Passkey name')
        ->assertPresent('[data-test="passkeys-section"]')
        ->assertPresent('[data-test="passkey-name-input"]')
        ->assertPresent('[data-test="add-passkey-button"]')
        ->assertDontSee('Register passkey')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
