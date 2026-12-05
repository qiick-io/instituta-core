<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;

/**
 * Header scope switcher (#497): hierarchy, type badges, unique accessible names, and
 * light / dark / narrow screenshots under docs/screenshots/scope-switcher/.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * @return array{user: User, organisation: Organisation, ownCompany: Company, client: Company, product: Product}
 */
function scopeSwitcherBrowserSeed(): array
{
    $organisation = Organisation::factory()->create(['name' => 'Instituta']);
    $ownCompany = Company::factory()->own()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Instituta',
    ]);
    $client = Company::factory()->client()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Acme Client',
    ]);
    $product = Product::factory()->create([
        'company_id' => $client->id,
        'name' => 'Portal',
    ]);
    $user = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);

    return compact('user', 'organisation', 'ownCompany', 'client', 'product');
}

it('names organisation and own company distinctly and shows type badges', function (string $scheme): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $pending = visit(route('dashboard', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertPresent('[data-test="scope-switcher"]')
        ->assertAttribute(
            '[data-test="scope-switcher"]',
            'aria-label',
            'Scope: Instituta, Organisation',
        )
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(1)
        ->click('[data-test="scope-switcher"]')
        ->assertSee('Organisation covers everything')
        ->assertSee('Organisation')
        ->assertSee('Your company')
        ->assertSee('Client')
        ->assertSee('Product')
        ->assertAttribute(
            '[role="menuitemradio"][aria-label="Instituta, Organisation"]',
            'aria-checked',
            'true',
        )
        ->assertPresent('[role="menuitemradio"][aria-label="Instituta, Your company"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Acme Client, Client"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Acme Client / Portal, Product"]');

    $page->screenshot(false, 'scope-switcher-'.$scheme);
    $source = base_path('tests/Browser/Screenshots/scope-switcher-'.$scheme.'.png');
    $destinationDirectory = base_path('docs/screenshots/scope-switcher');
    File::ensureDirectoryExists($destinationDirectory);
    File::copy($source, $destinationDirectory.'/'.$scheme.'.png');
})->with(['light', 'dark']);

it('captures the open switcher at 390px width', function (): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $page = visit(route('dashboard', absolute: false))
        ->inLightMode()
        ->resize(390, 844)
        ->click('[data-test="scope-switcher"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Instituta, Organisation"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Instituta, Your company"]');

    $page->screenshot(false, 'scope-switcher-390');
    $source = base_path('tests/Browser/Screenshots/scope-switcher-390.png');
    $destinationDirectory = base_path('docs/screenshots/scope-switcher');
    File::ensureDirectoryExists($destinationDirectory);
    File::copy($source, $destinationDirectory.'/390.png');
});

it('hides the switcher control when only one scope is visible', function (): void {
    $organisation = Organisation::factory()->create(['name' => 'Solo Org']);
    $user = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    $principal = app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    // Organisation owner normally expands child companies; with none, only the org scope remains.
    expect($principal)->not->toBeNull();

    $this->actingAs($user);

    visit(route('dashboard', absolute: false))
        ->inLightMode()
        ->assertMissing('[data-test="scope-switcher"]')
        ->assertSee('Solo Org')
        ->assertSee('Organisation')
        ->assertNoJavaScriptErrors();
});
