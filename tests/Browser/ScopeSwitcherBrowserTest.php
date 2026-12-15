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
 * Header scope switcher (#672 / #517 / #507 / #497): organisation-wide as All companies
 * with a layers icon and secondary org name, company rows keep building + role badges,
 * aligned radio rows, and light / dark / narrow screenshots under
 * docs/screenshots/scope-switcher/.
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

it('names organisation-wide as All companies with a distinct icon and secondary org name', function (string $scheme): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $pending = visit(route('dashboard', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertPresent('[data-test="scope-switcher"]')
        ->assertAttribute(
            '[data-test="scope-switcher"]',
            'aria-label',
            'Scope: All companies, Instituta',
        )
        ->assertSeeIn('[data-test="scope-switcher-name"]', 'All companies')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(1)
        ->click('[data-test="scope-switcher"]')
        ->assertSee('All companies is the shared layer for every company')
        ->assertSee('All companies')
        ->assertSee('Your company')
        ->assertSee('Client')
        ->assertSee('Product')
        ->assertAttribute(
            '[role="menuitemradio"][aria-label="All companies, Instituta"]',
            'aria-checked',
            'true',
        )
        ->assertSeeIn(
            '[role="menuitemradio"][aria-label="All companies, Instituta"] [data-test="scope-switcher-option-secondary"]',
            'Instituta',
        )
        ->assertPresent('[role="menuitemradio"][aria-label="Instituta, Your company"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Acme Client, Client"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Acme Client / Portal, Product"]');

    $page->screenshot(false, 'scope-switcher-'.$scheme);
    $source = base_path('tests/Browser/Screenshots/scope-switcher-'.$scheme.'.png');
    $destinationDirectory = base_path('docs/screenshots/scope-switcher');
    File::ensureDirectoryExists($destinationDirectory);
    File::ensureDirectoryExists($destinationDirectory.'/after');
    File::copy($source, $destinationDirectory.'/'.$scheme.'.png');
    File::copy($source, $destinationDirectory.'/after/'.$scheme.'.png');
})->with(['light', 'dark']);

it('aligns option icons and names and marks the selection with a trailing check', function (): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $page = visit(route('dashboard', absolute: false))
        ->inLightMode()
        ->click('[data-test="scope-switcher"]')
        ->assertPresent('[data-test="scope-switcher-option"]');

    $layout = $page->script(<<<'JS'
        () => {
            const options = Array.from(
                document.querySelectorAll('[data-test="scope-switcher-option"]'),
            );

            if (options.length < 2) {
                return null;
            }

            const iconLefts = options.map((option) => {
                const icon = option.querySelector('[data-test="scope-switcher-icon"]');

                return icon === null ? null : Math.round(icon.getBoundingClientRect().left);
            });
            const nameLefts = options.map((option) => {
                const name = option.querySelector('[data-test="scope-switcher-option-name"]');

                return name === null ? null : Math.round(name.getBoundingClientRect().left);
            });

            if (iconLefts.includes(null) || nameLefts.includes(null)) {
                return null;
            }

            const selected = options.find(
                (option) => option.getAttribute('aria-checked') === 'true',
            );
            const selectedIndicator = selected?.querySelector(
                '[data-slot="dropdown-menu-radio-item-indicator"] svg',
            );
            const selectedName = selected?.querySelector(
                '[data-test="scope-switcher-option-name"]',
            );
            const unselectedWithIndicator = options.filter(
                (option) =>
                    option.getAttribute('aria-checked') !== 'true'
                    && option.querySelector('[data-slot="dropdown-menu-radio-item-indicator"] svg') !== null,
            ).length;

            return {
                iconLefts,
                nameLefts,
                iconSpread: Math.max(...iconLefts) - Math.min(...iconLefts),
                nameSpread: Math.max(...nameLefts) - Math.min(...nameLefts),
                hasSelectedCheck: selectedIndicator !== null && selectedIndicator !== undefined,
                checkIsRightOfName:
                    selectedIndicator !== null
                    && selectedIndicator !== undefined
                    && selectedName !== null
                    && selectedName !== undefined
                    && selectedIndicator.getBoundingClientRect().left
                        > selectedName.getBoundingClientRect().right,
                unselectedWithIndicator,
            };
        }
    JS);

    expect($layout)->not->toBeNull()
        ->and($layout['iconSpread'])->toBe(0)
        ->and($layout['nameSpread'])->toBe(0)
        ->and($layout['hasSelectedCheck'])->toBeTrue()
        ->and($layout['checkIsRightOfName'])->toBeTrue()
        ->and($layout['unselectedWithIndicator'])->toBe(0);
});

it('captures the open switcher at 390px width', function (): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $page = visit(route('dashboard', absolute: false))
        ->inLightMode()
        ->resize(390, 844)
        ->click('[data-test="scope-switcher"]')
        ->assertPresent('[role="menuitemradio"][aria-label="All companies, Instituta"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Instituta, Your company"]');

    $page->screenshot(false, 'scope-switcher-390');
    $source = base_path('tests/Browser/Screenshots/scope-switcher-390.png');
    $destinationDirectory = base_path('docs/screenshots/scope-switcher');
    File::ensureDirectoryExists($destinationDirectory);
    File::ensureDirectoryExists($destinationDirectory.'/after');
    File::copy($source, $destinationDirectory.'/390.png');
    File::copy($source, $destinationDirectory.'/after/390.png');
});

it('matches the default toolbar control height next to page actions', function (): void {
    $seed = scopeSwitcherBrowserSeed();
    $this->actingAs($seed['user']);

    $page = visit(route('groups.index', absolute: false))->inLightMode();

    $heights = $page->script(<<<'JS'
        () => {
            const switcher = document.querySelector('[data-test="scope-switcher"]');
            const pageAction = Array.from(document.querySelectorAll('[data-slot="button"]'))
                .find((button) => button.textContent?.includes('New group'));

            if (!switcher || !pageAction) {
                return null;
            }

            const switcherBox = switcher.getBoundingClientRect();
            const actionBox = pageAction.getBoundingClientRect();
            const name = switcher.querySelector('[data-test="scope-switcher-name"]');
            const nameBox = name?.getBoundingClientRect();

            return {
                switcherHeight: Math.round(switcherBox.height),
                actionHeight: Math.round(actionBox.height),
                nameWidth: nameBox === undefined ? 0 : Math.round(nameBox.width),
                switcherWidth: Math.round(switcherBox.width),
            };
        }
    JS);

    expect($heights)->not->toBeNull()
        ->and($heights['switcherHeight'])->toBe($heights['actionHeight'])
        ->and($heights['nameWidth'])->toBeGreaterThan(40)
        ->and($heights['nameWidth'])->toBeLessThan($heights['switcherWidth']);

    $page->screenshot(false, 'scope-switcher-toolbar');
    $source = base_path('tests/Browser/Screenshots/scope-switcher-toolbar.png');
    $destinationDirectory = base_path('docs/screenshots/scope-switcher');
    File::ensureDirectoryExists($destinationDirectory.'/after');
    File::copy($source, $destinationDirectory.'/after/toolbar-light.png');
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
        ->assertSee('All companies')
        ->assertSee('Solo Org')
        ->assertNoJavaScriptErrors();
});
