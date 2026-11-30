<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * The compact filter bar of list pages: one row, chips only while a filter is active,
 * URL-synced values, and no standalone filter controls. Runs in the `ui-quality` browser job,
 * not in `php artisan test`.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    UserGroup::factory()->create([
        'name' => 'Filter bar team',
        'organisation_id' => $this->organisation->id,
    ]);
    $company = Company::factory()->client()->create([
        'organisation_id' => $this->organisation->id,
    ]);
    Product::factory()->create(['company_id' => $company->id]);

    $source = Source::factory()->create([
        'organisation_id' => $this->organisation->id,
    ]);
    Item::factory()->create([
        'organisation_id' => $this->organisation->id,
        'source_id' => $source->id,
        'title' => 'Filter bar rule',
        'area' => 'rules',
        'path' => 'rules/filter-bar.md',
        'stable_key' => 'rules/filter-bar',
        'visibility' => VisibilityEnum::Internal,
    ]);
    Principal::factory()->create([
        'organisation_id' => $this->organisation->id,
        'name' => 'Filter bar reporter',
    ]);
    Proposal::factory()->create([
        'organisation_id' => $this->organisation->id,
        'scope_id' => $this->organisation->id,
        'title' => 'Filter bar proposal',
    ]);
    GapReport::query()->create([
        'organisation_id' => $this->organisation->id,
        'scope_type' => 'organisation',
        'scope_id' => $this->organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Filter bar gap',
        'reported_by_principal_id' => Principal::query()
            ->where('organisation_id', $this->organisation->id)
            ->value('id'),
    ]);

    $this->admin = assignOrganisationRole(
        User::factory()->create(),
        RoleEnum::Admin->value,
        $this->organisation->id,
    );
    app(GrantOrganisationAccessAction::class)->execute(
        $this->admin,
        $this->organisation,
        BrainRoleEnum::Owner,
    );
    ApiKey::factory()->create([
        'owner_principal_id' => Principal::query()
            ->where('user_id', $this->admin->id)
            ->where('organisation_id', $this->organisation->id)
            ->value('id'),
        'scope_id' => $this->organisation->id,
    ]);
    $this->actingAs($this->admin);
});

/** The pages whose list chrome was migrated, with their route names. */
function filterBarPages(): array
{
    return [
        route('users.index', absolute: false),
        route('groups.index', absolute: false),
        route('activity.index', absolute: false),
        route('activity.agent-calls', absolute: false),
        route('clients.index', absolute: false),
        route('repositories.index', absolute: false),
        route('api-keys.index', absolute: false),
        route('resolved', absolute: false),
        route('review.proposals.index', absolute: false),
        route('review.gaps.index', absolute: false),
        route('graph', absolute: false),
    ];
}

/**
 * Assert the controls of the bar share one row and stay inside the viewport with usable
 * targets, after the bar's own ResizeObserver has settled.
 */
function assertFilterBarFits(string $path, int $width): void
{
    $page = visit($path)->inDarkMode()->resize($width, 800)->wait(0.2);

    $page->assertPresent('[data-slot="filter-bar"]')
        ->assertScript(
            "() => { const row = document.querySelector('[data-slot=\"filter-bar\"] > div'); const tops = Array.from(row.children).map((element) => element.getBoundingClientRect().top); return tops.every((top) => Math.abs(top - tops[0]) < 2); }",
            true,
        )
        ->assertScript(
            '() => document.documentElement.scrollWidth <= window.innerWidth + 1',
            true,
        )
        ->assertScript(
            "() => Array.from(document.querySelectorAll('[data-slot=\"filter-bar\"] button, [data-slot=\"filter-bar\"] input')).every((element) => { const box = element.getBoundingClientRect(); return box.width >= 24 && box.height >= 24; })",
            true,
        )
        ->assertNoJavaScriptErrors();
}

it('keeps the users list to one filter bar with no separate sort controls', function (): void {
    visit(route('users.index', absolute: false))
        ->inDarkMode()
        ->assertPresent('[data-slot="filter-bar"] input[type="search"]')
        ->assertNotPresent('[role="group"][aria-label="Active filters"]')
        ->assertNotPresent('[data-slot="page-header-filters"] [role="group"]')
        ->assertNotPresent('[aria-label="Sort"]')
        ->assertNoJavaScriptErrors();
});

it('shows a chip only while the groups trash filter is active and syncs its removal to the URL', function (): void {
    $page = visit(route('groups.index', ['trashed' => 1], absolute: false))
        ->inDarkMode()
        ->assertPresent('[role="group"][aria-label="Active filters"]')
        ->assertQueryStringHas('trashed', '1');

    $page->click('button[aria-label="Remove filter Trash"]')
        ->wait(0.2)
        ->assertNotPresent('[role="group"][aria-label="Active filters"]')
        ->assertQueryStringMissing('trashed')
        ->assertNoJavaScriptErrors();
});

it('restores a server-driven search from the URL', function (): void {
    visit(route('users.index', ['search' => 'filter-bar'], absolute: false))
        ->inDarkMode()
        ->assertValue('[data-slot="filter-bar"] input[type="search"]', 'filter-bar')
        ->assertQueryStringHas('search', 'filter-bar')
        ->assertNoJavaScriptErrors();
});

it('restores a client-side search from the URL without a server filter', function (): void {
    visit(route('resolved', ['search' => 'colour'], absolute: false))
        ->inDarkMode()
        ->assertValue('[data-slot="filter-bar"] input[type="search"]', 'colour')
        ->assertQueryStringHas('search', 'colour')
        ->assertNoJavaScriptErrors();
});

it('keeps the time range in the URL and updates it from the preset menu', function (): void {
    $today = now()->toDateString();

    visit(route('activity.index', absolute: false))
        ->inDarkMode()
        ->assertPresent('[data-slot="filter-bar"]')
        ->assertNotPresent('input[type="date"]')
        ->click('[aria-label*="Time range"]')
        ->press('Today')
        ->wait(0.3)
        ->assertQueryStringHas('date_from', $today)
        ->assertQueryStringHas('date_to', $today)
        ->assertNoJavaScriptErrors();
});

it('puts the search first, then the time range, and Filters last on a desktop row', function (): void {
    visit(route('activity.index', absolute: false))
        ->inDarkMode()
        ->resize(1440, 800)
        ->wait(0.2)
        ->assertScript(
            "() => { const row = Array.from(document.querySelector('[data-slot=\"filter-bar\"] > div').children); const search = row.findIndex((element) => element.querySelector('input[type=\"search\"]')); const filters = row.findIndex((element) => element.textContent.includes('Filters')); const time = row.findIndex((element) => (element.querySelector('button')?.getAttribute('aria-label') ?? '').includes('Time range')); return search === 0 && time === 1 && filters === row.length - 1; }",
            true,
        )
        ->assertNoJavaScriptErrors();
});

it('puts the view menu just before Filters, which stays last, on a desktop row', function (): void {
    visit(route('graph', absolute: false))
        ->inDarkMode()
        ->resize(1440, 800)
        ->wait(0.2)
        ->assertScript(
            "() => { const row = Array.from(document.querySelector('[data-slot=\"filter-bar\"] > div').children); const isView = (element) => element.matches('button[aria-label=\"View\"]') || element.querySelector('button[aria-label=\"View\"]') !== null; const search = row.findIndex((element) => element.querySelector('input[type=\"search\"]')); const filters = row.findIndex((element) => element.textContent.includes('Filters')); const view = row.findIndex(isView); return search === 0 && view === row.length - 2 && filters === row.length - 1; }",
            true,
        )
        ->assertNoJavaScriptErrors();
});

it('clears the filters and the search from the Filters menu in one action', function (): void {
    visit(route('groups.index', ['trashed' => 1, 'search' => 'filter-bar'], absolute: false))
        ->inDarkMode()
        ->resize(1440, 800)
        ->wait(0.2)
        ->click('[data-slot="filter-bar"] button:has-text("Filters")')
        ->press('Clear all filters')
        ->wait(0.4)
        ->assertQueryStringMissing('trashed')
        ->assertQueryStringMissing('search')
        ->assertScript("() => document.activeElement?.textContent.includes('Filters')", true)
        ->assertNoJavaScriptErrors();
});

it('fits every migrated page without horizontal overflow at phone, tablet and desktop widths', function (int $width): void {
    foreach (filterBarPages() as $path) {
        assertFilterBarFits($path, $width);
    }
})->with([320, 390, 768, 1440]);
