<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\RoleEnum;
use App\Models\BrainArea;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en'])));
});

it('creates a role with the shared footer and keeps a draft on Cancel', function (string $scheme): void {
    $pending = visit(route('roles.create', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->fill('#role_name', 'editor')
        ->click('label[for="permission-can-show-users"]')
        ->assertAttribute('#permission-can-show-users', 'aria-checked', 'true')
        ->assertAttribute('[data-slot="field-set"]:has(#permission-can-show-users) [id^="section-"]', 'aria-checked', 'mixed')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'role-form-'.$scheme)
        ->click('[data-test="role-form-cancel"]')
        ->press('Keep editing')
        ->assertValue('#role_name', 'editor')
        ->click('[data-test="role-form-primary"]');
    confirmBrowserIdentity($page)->assertPathIs(route('roles.index', absolute: false))->assertNoJavaScriptErrors();

    expect(Role::findByName('editor')->permissions->pluck('name')->all())->toBe(['can-show-users']);
})->with(['light', 'dark']);

it('shows a built-in role without a save button', function (): void {
    visit(route('roles.edit', Role::findByName(RoleEnum::Admin->value), absolute: false))
        ->assertDisabled('#role_name')
        ->assertNotPresent('[data-test="role-form-primary"]')
        ->press('Cancel')
        ->assertPathIs(route('roles.index', absolute: false));
});

it('saves both AI client switches with one button', function (string $scheme): void {
    $pending = visit(route('instance.integrations.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertCount('main form button[type="submit"]', 1)
        ->assertDisabled('main form button[type="submit"]')
        ->click('label:has-text("Allow Client ID Metadata Documents")')
        ->assertEnabled('main form button[type="submit"]')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'mcp-oauth-'.$scheme)
        ->click('main form button[type="submit"]');
    confirmBrowserIdentity($page)->waitForText('Saved')
        ->assertDisabled('main form button[type="submit"]')
        ->assertNoJavaScriptErrors();

    $settings = app(SettingsRepositoryService::class);
    expect($settings->isMcpCimdAllowed())->toBeFalse()->and($settings->isMcpOAuthAllowed())->toBeTrue();
})->with(['light', 'dark']);

it('uses the shared footer in the client drawer and the areas dialog', function (string $scheme): void {
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute(auth()->user(), $organisation, BrainRoleEnum::Owner);

    $pending = visit(route('clients.index', ['new' => 1], absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertCount('[data-slot="drawer-footer"] button', 2)
        ->resize(390, 844)
        // The primary comes first on phones, for the eye and for Tab.
        ->assertScript("document.querySelector('[data-slot=drawer-footer] button').type === 'submit'")
        ->screenshot(false, 'client-footer-'.$scheme)
        ->press('Cancel')
        ->assertNotPresent('[data-slot="drawer-footer"]')
        ->resize(1280, 900)
        ->navigate(route('dashboard', absolute: false))
        ->press('Manage areas')
        ->fill('#manage_area_name', 'Legal')
        ->screenshot(false, 'areas-dialog-'.$scheme)
        ->press('Create area')
        ->assertNotPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();
    expect(BrainArea::query()->sole()->name)->toBe('Legal');
})->with(['light', 'dark']);

it('keeps refusing a stale settings form until the page is reloaded', function (): void {
    $settings = app(SettingsRepositoryService::class);
    $refusal = 'The settings changed after you opened this page.';
    $save = 'main form button[type="submit"]';
    $page = visit(route('instance.edit', absolute: false))->fill('#app_name', 'First')->click($save)->waitForText('Saved');

    // The form adopts the revision of its own save. An invalid save must not adopt a later one.
    $settings->save(['app_name' => 'Saved by someone else']);
    $page->fill('#app_name', 'Mine')->fill('#report_bug_url', 'not a url')->click($save)->wait(1)->assertDontSee($refusal)
        ->fill('#report_bug_url', '')->click($save)->waitForText($refusal)
        ->assertNoAccessibilityIssues()
        ->click($save)->wait(1)->assertSee($refusal);
    expect($settings->revision())->toBe(2);

    $page->refresh()->assertValue('#app_name', 'Saved by someone else')->fill('#app_name', 'Mine')->click($save)->waitForText('Saved')
        ->assertDontSee($refusal)->assertNoJavaScriptErrors();
    expect($settings->revision())->toBe(3);
});
