<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Choosing a move destination and pressing the drawer Save must refuse with
 * feedback pointing at Review move — never a silent success that leaves the
 * source unmoved.
 */
it('refuses Save when a move destination is selected but not reviewed', function (): void {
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
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'company_id' => null,
        'product_id' => null,
        'name' => 'App Ui',
        'remote_url' => 'https://github.com/qiick-io/app-ui',
        'sync_interval_minutes' => null,
    ]);

    $this->actingAs($owner);
    $page = visit(route('repositories.index', absolute: false))->inLightMode();
    $moveTrigger = '[data-test="source-move-section"] [data-slot="collapsible-trigger"]';
    $reviewMove = '[data-test="source-review-move"]';

    $page->click('tbody button[aria-label="More actions"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->assertSee('Edit source')
        ->click($moveTrigger)
        ->assertAttribute($moveTrigger, 'aria-expanded', 'true')
        ->click('[data-test="source-move-section"] [role="combobox"]')
        ->click('[role="option"]:has-text("Acme Client")')
        ->assertVisible($reviewMove.'.border-primary')
        ->press('Save changes')
        ->assertSee('A move destination is selected. Press Review move to confirm it')
        ->assertVisible('[data-test="pending-move-save-blocked"]')
        ->assertSee('Edit source')
        ->assertNoJavaScriptErrors();

    expect($source->refresh()->company_id)->toBeNull()
        ->and($source->scope_type)->toBe(ScopeTypeEnum::Organisation);
});
