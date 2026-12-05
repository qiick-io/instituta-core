<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * The command palette (#430, app-ui optional pattern `command-palette`): it lists the Settings
 * pages from the settings menu, keeps record results out of Recent, and leaves nothing behind
 * for the next account on the same browser, in light and dark.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('lists the Settings pages from the settings menu and opens one', function (string $scheme): void {
    $this->actingAs(User::factory()->create());

    $path = route('dashboard', absolute: false);
    ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'settings appear')
        ->assertSee('Settings › Instance')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('appearance.edit', absolute: false))
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('updates the appearance action when the system theme changes while the palette is open', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit(route('dashboard', absolute: false))->inLightMode();
    $page->page()->context()->addInitScript(<<<'JS'
        const originalMatchMedia = window.matchMedia.bind(window);
        const systemTheme = Object.assign(new EventTarget(), { matches: false });
        window.matchMedia = (query) => query === '(prefers-color-scheme: dark)'
            ? systemTheme
            : originalMatchMedia(query);
        window.setSystemTheme = (isDark) => {
            systemTheme.matches = isDark;
            systemTheme.dispatchEvent(new Event('change'));
        };
        JS);

    $page->refresh()
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'switch to')
        ->assertSee('Switch to dark mode');

    $page->script('window.setSystemTheme(true)');
    $page->assertPresent('html.dark')->assertSee('Switch to light mode');

    $page->script('window.setSystemTheme(false)');
    $page->assertMissing('html.dark')->assertSee('Switch to dark mode');
});

it('keeps record results out of Recent and clears it on sign-out, so the next account never sees them', function (string $scheme): void {
    config(['session.driver' => 'database']);

    // One container serves the browser: forget the guard after each response so a sign-in takes effect.
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });

    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    $nextUser = User::factory()->create();
    $role = Role::query()->create(['name' => 'release-managers', 'guard_name' => 'web', 'organisation_id' => null]);
    $login = route('login', absolute: false);
    $dashboard = route('dashboard', absolute: false);

    $page = ($scheme === 'dark' ? visit($login)->inDarkMode() : visit($login)->inLightMode())
        ->type('email', $superAdmin->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard)
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'release')
        ->wait(1)
        ->assertSee('release-managers')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('roles.edit', $role->id, false))
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'settings appear')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('appearance.edit', absolute: false))
        ->keys('#main-content', 'ControlOrMeta+k')
        ->assertSee('Recent')
        ->assertDontSeeIn('[role="dialog"]', 'release-managers');

    // Storage holds the page's id under the user's key, and nothing of the role.
    expect($page->script("() => JSON.parse(localStorage.getItem('instituta.palette.recent.{$superAdmin->public_id}'))"))
        ->toBe(['nav:Settings › Instance › Appearance']);

    $page->keys('[cmdk-input]', 'Escape')
        ->navigate($dashboard)
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs($login);

    expect($page->script("() => Object.keys(localStorage).filter((key) => key.startsWith('instituta.palette.recent'))"))->toBe([]);

    $page->type('email', $nextUser->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard)
        ->keys('#main-content', 'ControlOrMeta+k')
        ->assertDontSee('Recent')
        ->assertDontSeeIn('[role="dialog"]', 'release-managers')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
