<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Data\BrainCallUsageData;
use App\Models\BrainArea;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainUsageTotalsService;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Support\Selector;

/** An owner whose brain was used every day for a month. */
function valueDashboardOwner(): User
{
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->create(['proposed_by_principal_id' => $owner->principals()->sole()->id]);

    $calls = $hits = [];
    foreach (['rules' => 'Refund handling', 'notes' => 'Tone of voice'] as $area => $title) {
        $item = Item::factory()->create(['organisation_id' => $organisation->id, 'source_id' => $source->id, 'area' => $area, 'title' => $title]);
        ItemSection::factory()->for($item)->create(['anchor' => 'first', 'heading' => $title.' section']);
        foreach (range(0, 29) as $daysAgo) {
            $hits[] = [
                'item_id' => $item->id, 'day' => now('UTC')->subDays($daysAgo)->toDateString(), 'section_key' => BrainCallUsageData::sectionKey($item->id, 'first'),
                'organisation_id' => $organisation->id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'read_hits' => $area === 'rules' ? 1 + ($daysAgo * 7) % 40 : $daysAgo % 3,
            ];
        }
    }
    foreach (range(0, 29) as $daysAgo) {
        foreach (['claude' => 6, 'codex' => 3] as $client => $count) {
            $calls[] = [
                'day' => now('UTC')->subDays($daysAgo)->toDateString(), 'bucket' => "{$client}{$daysAgo}", 'organisation_id' => $organisation->id,
                'company_id' => null, 'product_id' => null, 'operation' => 'context', 'client_type' => $client, 'activity_type' => null, 'top_visibility' => 'internal',
                ...BrainUsageTotalsService::NO_CALLS, 'calls' => $count + $daysAgo % 4, 'tasks' => 2, 'governing_calls' => $count, 'evidence_calls' => $daysAgo % 4,
            ];
        }
    }
    app(BrainUsageTotalsService::class)->addCalls($calls);
    app(BrainUsageTotalsService::class)->addItems($hits);
    DB::table('brain_client_type_groups')->insert(array_map(static fn (string $client): array => [
        'organisation_id' => $organisation->id, 'client_type' => $client, 'display' => 'own', 'day' => now('UTC')->toDateString(),
    ], ['claude', 'codex']));

    return $owner;
}

it('opens the value tab from the dashboard and changes the period', function (): void {
    $this->actingAs(valueDashboardOwner());

    visit(route('dashboard', absolute: false))
        ->click('Value')
        ->assertPathIs(route('dashboard.value', absolute: false))
        ->assertSee('Repeat errors after approval')
        ->assertSee('Useful recalls')
        ->assertSee('Lessons ended within 30 days')
        ->assertPresent(Selector::getByRoleSelector('link', ['name' => 'Open reviews 1', 'exact' => true]))
        ->assertSee('What context calls returned')
        ->click('30 days')
        ->assertQueryStringHas('period', '30')
        ->assertSee('Review cost')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
});

it('opens an area of the heatmap and reads its cells with the keyboard', function (): void {
    $this->actingAs(valueDashboardOwner());
    $today = now('UTC')->format('M j');

    visit(route('dashboard.activity', absolute: false))
        ->assertSee('Never used in 90 days')
        ->click(Selector::getByRoleSelector('button', ['name' => 'Show details of Rules', 'exact' => true]))
        ->assertPresent(Selector::getByRoleSelector('button', ['name' => 'Show details of Refund handling', 'exact' => true]))
        ->keys('[role=grid] [tabindex="0"]', 'End')
        ->keys('[role=grid] [tabindex="0"]', 'ArrowLeft')
        ->assertSee("Rules, {$today}, 1 served")
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
});

it('fits a phone in dark mode without scrolling sideways', function (string $route, string $lastCard): void {
    $this->actingAs(valueDashboardOwner());

    visit(route($route, ['period' => 30], absolute: false))->on()->mobile()->inDarkMode()
        ->assertSee($lastCard)
        ->assertScript('document.documentElement.scrollWidth <= document.documentElement.clientWidth')
        ->assertNoAccessibilityIssues();
})->with([
    'value' => ['dashboard.value', 'Review cost'],
    'activity' => ['dashboard.activity', 'Never used in 90 days'],
]);

it('lets an owner create and rename an area', function (): void {
    $this->actingAs(valueDashboardOwner());

    $page = visit(route('dashboard', absolute: false))
        ->click('Manage areas')
        ->fill('#manage_area_name', 'Recipes')
        // The dialog fades in, and axe would measure its half-transparent colours.
        ->wait(0.5)
        ->assertNoAccessibilityIssues()
        ->click('Create area')
        ->waitForText('Area created.')
        ->click('Manage areas')
        ->click('#manage_area_key')
        ->click(Selector::getByRoleSelector('option', ['name' => 'Rules', 'exact' => true]))
        ->assertSee('The key stays rules.')
        ->fill('#manage_area_name', 'House rules')
        ->click('Rename area')
        ->waitForText('Area renamed.');

    $page->assertSee('House rules')->assertNoJavaScriptErrors();
    expect(BrainArea::query()->orderBy('key')->pluck('name', 'key')->all())->toBe(['recipes' => 'Recipes', 'rules' => 'House rules']);
});
