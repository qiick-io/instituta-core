<?php

declare(strict_types=1);

use App\Models\User;

it('keeps a private page out of reach of Back after signing out', function (): void {
    $user = User::factory()->create(['email' => 'private-profile@example.test', 'locale' => 'en']);
    $profile = route('profile.edit', absolute: false);

    $page = visit('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs('/dashboard')
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[role="menuitem"][href="'.$profile.'"]')
        ->assertPathIs($profile)
        ->assertValue('input[name="email"]', $user->email)
        ->assertScript('window.history.state?.page instanceof ArrayBuffer');

    $page->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs('/login')
        ->back()
        ->assertPathIs('/login')
        ->assertValue('input[name="email"]', '')
        ->assertNoJavaScriptErrors();
});
