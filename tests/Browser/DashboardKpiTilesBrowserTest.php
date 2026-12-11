<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use Pest\Browser\Support\Selector;

/**
 * The dashboard's key numbers are KPI tiles: each one link, named by its label and value,
 * that opens the list it counts (app-ui docs/charts.md, key numbers row). The link itself
 * has no box (a stretched ::after covers the tile), so it is asserted present, not visible.
 */
function kpiTileLink(string $name): string
{
    return Selector::getByRoleSelector('link', ['name' => $name, 'exact' => true]);
}

/**
 * A user with the given role in an organisation holding two items and one open proposal.
 */
function kpiDashboardUser(RoleEnum $role): User
{
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);

    foreach ([1, 2] as $position) {
        Item::factory()->create([
            'organisation_id' => $organisation->id,
            'source_id' => $source->id,
            'area' => 'rules',
            'path' => "rules/{$position}.md",
            'stable_key' => "rules/{$position}",
            'visibility' => VisibilityEnum::Internal,
        ]);
    }

    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);
    Proposal::factory()->create(['proposed_by_principal_id' => $user->principals()->sole()->id]);

    return $user;
}

it('opens the open proposals from their tile', function (): void {
    $this->actingAs(kpiDashboardUser(RoleEnum::Owner));

    visit(route('dashboard', absolute: false))
        ->assertPresent(kpiTileLink('Items 2'))
        ->assertPresent(kpiTileLink('Sources 1'))
        ->assertPresent(kpiTileLink('Active API keys 0'))
        ->keys(kpiTileLink('Open proposals 1'), 'Enter')
        ->assertPathIs(route('review.proposals.index', absolute: false))
        ->assertQueryStringHas('status', 'open')
        ->assertNoJavaScriptErrors();
});

it('shows a member the areas covered instead of the keys they cannot open', function (): void {
    $this->actingAs(kpiDashboardUser(RoleEnum::Member));

    visit(route('dashboard', absolute: false))
        ->assertPresent(kpiTileLink('Items 2'))
        ->assertMissing(kpiTileLink('Active API keys 0'))
        ->keys(kpiTileLink('Areas covered 1/8'), 'Enter')
        ->assertPathIs(route('explorer.index', absolute: false))
        ->assertNoJavaScriptErrors();
});
