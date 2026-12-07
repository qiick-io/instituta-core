<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\CompanyKindEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * An admin reaches Groups from the sidebar, creates a group in the drawer and finds it in the
 * list (#258). Runs in the `ui-quality` browser job, not in `php artisan test`.
 */
it('creates a user group from the drawer, in light and dark', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    UserGroup::factory()->create(['name' => 'Support team', 'organisation_id' => $organisation->id]);
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value, $organisation->id);
    $this->actingAs($admin);
    $start = visit(route('groups.index', absolute: false));
    $page = $mode === 'dark' ? $start->inDarkMode() : $start->inLightMode();

    $page->assertSee('Support team')
        ->assertPresent('nav a[href$="/groups"]')
        ->assertNoAccessibilityIssues(1)
        ->click('New group')
        ->fill('#group_name', 'Content editors')
        ->fill('#group_description', 'Writes the brand pages')
        ->press('Create')
        ->assertSee('Content editors')
        ->assertNoJavaScriptErrors();

    expect(UserGroup::query()->where('name', 'Content editors')->exists())->toBeTrue();
})->with(['light', 'dark']);

it('searches company scopes and saves the selected Brain grant', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->create([
        'organisation_id' => $organisation->id,
        'kind' => CompanyKindEnum::Client,
        'name' => 'Acme',
    ]);
    $admin = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    app(GrantOrganisationAccessAction::class)->execute($admin, $organisation, BrainRoleEnum::Owner);
    $this->actingAs($admin);

    $page = visit(route('groups.index', absolute: false));
    $page->click('New group')
        ->fill('#group_name', 'Acme editors')
        ->click('#group_brain_scope');

    $browserPage = $page->page();
    $search = $browserPage->getByRole('combobox', ['name' => 'Search', 'exact' => true]);
    $search->fill('Acme');
    $browserPage->getByRole('option', ['name' => 'Client: Acme', 'exact' => true])->click();

    $page->press('Create')->waitForText('Acme editors');

    $group = UserGroup::query()->where('name', 'Acme editors')->sole();
    $grant = app(BrainGrantService::class)->forGroup($group)->sole();
    expect($grant->scopeId)->toBe($company->id)
        ->and($grant->role)->toBe(BrainRoleEnum::Member);
});
