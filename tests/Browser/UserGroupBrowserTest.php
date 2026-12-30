<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\CompanyKindEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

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
        ->press('Create group');
    confirmBrowserIdentity($page)
        ->assertSee('Content editors')
        ->assertNoJavaScriptErrors();

    expect(UserGroup::query()->where('name', 'Content editors')->exists())->toBeTrue();
})->with(['light', 'dark']);

it('opens and shares the group edit drawer using its public ID', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $group = UserGroup::factory()->create(['name' => 'Support team', 'organisation_id' => $organisation->id]);
    $admin = assignOrganisationRole(User::factory()->create(['locale' => 'en']), RoleEnum::Admin->value, $organisation->id);
    $this->actingAs($admin);

    $index = route('groups.index', ['search' => $group->name], absolute: false);
    $page = visit($index);
    $page = $mode === 'dark' ? $page->inDarkMode() : $page->inLightMode();

    $page->click('Support team')
        ->assertValue('#group_name', $group->name)
        ->assertQueryStringHas('edit', $group->public_id)
        ->assertQueryStringHas('search', $group->name);

    visit(route('groups.index', ['search' => $group->name, 'edit' => $group->public_id], absolute: false))
        ->assertValue('#group_name', $group->name)
        ->assertNoJavaScriptErrors();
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

    confirmBrowserIdentity($page->press('Create group'))->waitForText('Acme editors');

    $group = UserGroup::query()->where('name', 'Acme editors')->sole();
    $grant = app(BrainGrantService::class)->forGroup($group)->sole();
    expect($grant->scopeId)->toBe($company->id)
        ->and($grant->role)->toBe(BrainRoleEnum::Member);
});

it('selects all ordinary groups while leaving the instance group unchecked', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    UserGroup::factory()->create(['name' => 'Support team', 'organisation_id' => $organisation->id]);
    $admin = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    app(GrantOrganisationAccessAction::class)->execute($admin, $organisation, BrainRoleEnum::Owner);
    $instanceGroup = UserGroup::query()->where('is_instance', true)->sole();
    $this->actingAs($admin);

    $page = visit(route('groups.index', absolute: false));
    $all = $page->page()->getByRole('checkbox', ['name' => 'Select all', 'exact' => true]);
    $instance = $page->page()->getByRole('checkbox', ['name' => 'Select '.$instanceGroup->name, 'exact' => true]);
    $all->click();

    $page->assertVisible('thead button[role="checkbox"][aria-checked="true"]');
    expect($all->getAttribute('aria-checked'))->toBe('true')
        ->and($instance->getAttribute('aria-checked'))->toBe('false')
        ->and($instance->isDisabled())->toBeTrue();
});

/**
 * Permanent bulk delete requires the exact phrase, blocks dismiss while pending, and keeps a
 * recoverable server rejection inside the open confirmation (app-ui destructive actions / #700).
 */
it('keeps permanent bulk delete confirmation interactive through phrase, pending and failure', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $organisation = Organisation::factory()->create();
    $role = Role::query()->firstOrCreate([
        'name' => 'groups-manager-browser',
        'guard_name' => 'web',
        'organisation_id' => null,
    ]);
    $role->syncPermissions(array_map(
        fn (PermissionEnum $permission): string => $permission->value,
        [
            PermissionEnum::CanShowGroups,
            PermissionEnum::CanCreateGroups,
            PermissionEnum::CanEditGroups,
            PermissionEnum::CanDeleteGroups,
            PermissionEnum::CanRestoreGroups,
            PermissionEnum::CanForceDeleteGroups,
        ],
    ));
    $manager = assignOrganisationRole(User::factory()->create(['locale' => 'en']), $role, $organisation->id);

    $group = UserGroup::factory()->create([
        'name' => 'Locked vault',
        'organisation_id' => $organisation->id,
    ]);
    writeGroupFixture($group, fn ($write) => $write->syncRoles($group, [
        Role::findByName(RoleEnum::SuperAdmin->value)->id,
    ], isProvisioning: true));
    writeGroupFixture($group, fn ($write) => $write->delete($group, isProvisioning: true));

    $this->actingAs($manager);

    $page = visit(route('groups.index', ['trashed' => 1], absolute: false))->inLightMode();
    $page->page()->context()->addInitScript(<<<'JS'
        window.__bulkActionPosts = 0;
        window.__delayBulkActions = false;
        const OriginalXHR = window.XMLHttpRequest;
        window.XMLHttpRequest = function () {
            const xhr = new OriginalXHR();
            const originalOpen = xhr.open.bind(xhr);
            const originalSend = xhr.send.bind(xhr);
            let requestUrl = '';
            xhr.open = function (method, url, ...rest) {
                requestUrl = String(url);
                return originalOpen(method, url, ...rest);
            };
            xhr.send = function (...args) {
                if (requestUrl.includes('/groups/bulk-actions')) {
                    window.__bulkActionPosts += 1;
                    if (window.__delayBulkActions) {
                        window.setTimeout(() => originalSend(...args), 1500);
                        return;
                    }
                }
                return originalSend(...args);
            };
            return xhr;
        };
        JS);
    $page->refresh()
        ->assertSee('Locked vault')
        ->click('button[aria-label="Select Locked vault"]')
        ->click('Delete permanently')
        ->assertPresent('[role="alertdialog"]')
        ->assertDisabled('[data-test="confirm-destructive"]');

    $page->fill('[data-test="confirm-destructive-typed"]', 'Delete 1 group permanently')
        ->assertDisabled('[data-test="confirm-destructive"]')
        ->keys('[data-test="confirm-destructive-typed"]', 'Enter');

    expect($page->script('() => window.__bulkActionPosts'))->toBe(0);

    $page->fill('[data-test="confirm-destructive-typed"]', ' delete 1 group permanently ')
        ->assertDisabled('[data-test="confirm-destructive"]')
        ->keys('[data-test="confirm-destructive-typed"]', 'Escape')
        ->assertMissing('[role="alertdialog"]');

    $page->click('Delete permanently')
        ->assertPresent('[role="alertdialog"]')
        ->assertValue('[data-test="confirm-destructive-typed"]', '')
        ->assertDisabled('[data-test="confirm-destructive"]');

    $page->script('() => { window.__delayBulkActions = true; }');
    $page->fill('[data-test="confirm-destructive-typed"]', 'delete 1 group permanently')
        ->assertEnabled('[data-test="confirm-destructive"]')
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($page)
        ->assertDisabled('button:has-text("Cancel")')
        ->keys('[data-test="confirm-destructive-typed"]', 'Escape')
        ->assertPresent('[role="alertdialog"]')
        ->waitForText('You cannot change groups that carry roles you cannot grant.')
        ->assertPresent('[data-test="confirm-destructive-error"]')
        ->assertSee('Locked vault');

    // The challenged request and its confirmed retry.
    expect($page->script('() => window.__bulkActionPosts'))->toBe(2)
        ->and(UserGroup::withTrashed()->whereKey($group->id)->exists())->toBeTrue();

    $page->click('Cancel')
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();
});
