<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Models\Company;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Opening an organisation-scoped git source used to leave the form dirty when the
 * host-matching credential effect filled git_credential_id after setDefaults,
 * which disabled Move. The hydrate payload must already include that value.
 */
it('keeps move enabled when opening a source that only needs host credential normalisation', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create(['name' => 'Example organisation']);
    $owner = User::factory()->create([
        'first_name' => 'Example',
        'last_name' => 'Operator',
        'locale' => 'en',
    ]);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    assignOrganisationRole($owner, ApplicationRoleEnum::Admin, $organisation->id);
    Company::factory()->client()->for($organisation)->create(['name' => 'Acme Client']);
    GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'created_by' => $owner->id,
        'name' => 'GitHub connection',
        'host' => 'github.com',
    ]);
    Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'company_id' => null,
        'product_id' => null,
        'name' => 'App Ui',
        'remote_url' => 'https://github.com/qiick-io/app-ui',
        'connection_id' => null,
        'sync_interval_minutes' => null,
    ]);

    $this->actingAs($owner);
    $page = visit(route('repositories.index', absolute: false))->inLightMode();
    $moveTrigger = '[data-test="source-move-section"] [data-slot="collapsible-trigger"]';
    $companyCombobox = '[data-test="source-move-section"] [role="combobox"]';
    $page->click('tbody button[aria-label="More actions"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->assertSee('Edit source')
        ->click($moveTrigger)
        ->assertAttribute($moveTrigger, 'aria-expanded', 'true')
        ->assertDontSee('Save your source settings before moving it')
        ->assertDontSee('Save your unsaved changes to')
        ->assertEnabled($companyCombobox)
        ->assertNoJavaScriptErrors();

    $page->fill('#source_name', 'App UI renamed')
        ->assertSee('Save your unsaved changes to Name before moving it')
        ->assertDisabled($companyCombobox);
});
