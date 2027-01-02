<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainHealthService;
use App\Services\BrainMapService;
use App\Services\GroupBrainScopesService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * An organisation with one synced source and `$itemsCount` internal rules items (one section each).
 *
 * @return array{organisation: Organisation, source: Source}
 */
function dashboardOrganisation(string $name, int $itemsCount): array
{
    $organisation = Organisation::factory()->create(['name' => $name]);
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'name' => "{$name} notes",
    ]);

    foreach (range(1, $itemsCount) as $position) {
        $item = Item::factory()->create([
            'organisation_id' => $organisation->id,
            'source_id' => $source->id,
            'area' => 'rules',
            'path' => "rules/{$position}.md",
            'stable_key' => "rules/{$position}",
            'visibility' => VisibilityEnum::Internal,
        ]);
        ItemSection::factory()->create(['item_id' => $item->id]);
    }

    return ['organisation' => $organisation, 'source' => $source];
}

/**
 * A user with a perimeter in the organisation.
 */
function dashboardUser(Organisation $organisation, RoleEnum $role): User
{
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

    return $user;
}

it('redirects guests to the login page', function (): void {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('shows the empty state to a user without a perimeter', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('hasPerimeter', false)
            ->missing('contentStats'));
});

it('shows an owner the content, sources, proposals, keys and activity of their organisation only', function (): void {
    ['organisation' => $acme, 'source' => $acmeSource] = dashboardOrganisation('Acme', 3);
    dashboardOrganisation('Globex', 5);
    $owner = dashboardUser($acme, RoleEnum::Owner);
    $ownerPrincipal = $owner->principals()->sole();

    Proposal::factory()->create(['proposed_by_principal_id' => $ownerPrincipal->id, 'title' => 'Add a naming rule']);
    Proposal::factory()->accepted()->create(['proposed_by_principal_id' => $ownerPrincipal->id]);
    ApiKey::factory()->create(['owner_principal_id' => $ownerPrincipal->id]);
    ApiKey::factory()->create(['owner_principal_id' => $ownerPrincipal->id, 'expires_at' => now()->addDays(10)]);
    ApiKey::factory()->revoked()->create(['owner_principal_id' => $ownerPrincipal->id]);
    activity('keys')
        ->causedBy($owner)
        ->event('created')
        ->withProperties(['organisation_id' => $acme->id])
        ->log('acme-key-created');

    $this->actingAs($owner)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('hasPerimeter', true)
            ->loadDeferredProps('overview', fn (Assert $deferred) => $deferred
                ->where('contentStats.items_count', 3)
                ->where('contentStats.sections_count', 3)
                ->where('contentStats.areas_covered', 1)
                ->where('areaCounts', [['area' => 'rules', 'name' => null, 'count' => 3]])
                ->has('sources', 1)
                ->where('sources.0.id', $acmeSource->id)
                ->where('sources.0.items_count', 3)
                ->where('proposals.open_count', 1)
                ->where('proposals.recent.0.title', 'Add a naming rule')
                ->where('apiKeys', ['active_count' => 2, 'expiring_soon_count' => 1])
                ->where('latestActivity.0.description', 'acme-key-created')
                ->where('latestActivity', fn ($events): bool => collect($events)->every(
                    fn (array $event): bool => $event['organisation_id'] === $acme->id,
                ))));
});

it('hides keys and activity from members, like their own pages', function (): void {
    ['organisation' => $acme] = dashboardOrganisation('Acme', 2);
    $member = dashboardUser($acme, RoleEnum::Member);

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps('overview', fn (Assert $deferred) => $deferred
                ->where('contentStats.items_count', 2)
                ->where('apiKeys', null)
                ->where('latestActivity', null)));
});

it('counts only the items a guest grant can read', function (): void {
    ['organisation' => $acme] = dashboardOrganisation('Acme', 2);
    $guest = dashboardUser($acme, RoleEnum::Guest);

    $this->actingAs($guest)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps('overview', fn (Assert $deferred) => $deferred
                ->where('contentStats.items_count', 0)
                ->where('areaCounts', [])));
});

it('counts only readable items in the selected client product and filters group areas', function (): void {
    $organisation = Organisation::factory()->create();
    $selectedProduct = Product::factory()->for(Company::factory()->client()->for($organisation))->create();
    $otherProduct = Product::factory()->for(Company::factory()->client()->for($organisation))->create();
    $sourceFor = fn (Product $product): Source => Source::factory()->create([
        'organisation_id' => $organisation->id,
        'company_id' => $product->company_id,
        'product_id' => $product->id,
        'scope_type' => ScopeTypeEnum::Product,
    ]);
    $selectedSource = $sourceFor($selectedProduct);
    $otherSource = $sourceFor($otherProduct);
    $itemFor = function (Source $source, string $area, array $attributes = []): Item {
        $item = Item::factory()->for($source)->create([
            'organisation_id' => $source->organisation_id,
            'company_id' => $source->company_id,
            'product_id' => $source->product_id,
            'area' => $area,
            ...$attributes,
        ]);
        ItemSection::factory()->for($item)->create();

        return $item;
    };
    $overdue = ['review_date' => now()->subDay()];
    $visible = $itemFor($selectedSource, 'client-playbooks', $overdue);
    $itemFor($selectedSource, 'private-playbooks', [...$overdue, 'visibility' => VisibilityEnum::Restricted]);
    $itemFor($otherSource, 'other-client', $overdue);
    $itemFor($selectedSource, 'rules');

    $owner = User::factory()->create();
    $principal = Principal::factory()->for($organisation)->for($owner)->create();
    createBrainGrant([
        'principal_id' => $principal->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $this->actingAs($owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => ScopeTypeEnum::Product->value,
        SessionPerimeterService::SESSION_SCOPE_ID => $selectedProduct->id,
    ])->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.perimeter.scope_id', $selectedProduct->id)
            ->loadDeferredProps('overview', fn (Assert $deferred) => $deferred
                ->where('contentStats.items_count', 2)
                ->where('contentStats.sections_count', 2)
                ->where('contentStats.areas_covered', 2)
                ->where('areaCounts', [
                    ['area' => 'client-playbooks', 'name' => null, 'count' => 1],
                    ['area' => 'rules', 'name' => null, 'count' => 1],
                ])
                ->where('health.counts', [BrainHealthService::CODE_REVIEW_OVERDUE => 1])
                ->where('health.issues.0.item', $visible->id)));

    // Group area options use the organisation owner grant, including readable areas in other products.
    expect(app(GroupBrainScopesService::class)->areasFor($owner))
        ->toBe([...BrainMapService::AREAS, 'client-playbooks', 'other-client']);
});

it('ignores a principal of another user', function (): void {
    ['organisation' => $acme] = dashboardOrganisation('Acme', 2);
    Principal::factory()->create(['organisation_id' => $acme->id, 'type' => 'person']);

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('hasPerimeter', false));
});

it('counts a large brain without binding every item to one statement', function (): void {
    ['organisation' => $acme, 'source' => $source] = dashboardOrganisation('Acme', 1);
    $item = Item::query()->where('source_id', $source->id)->sole();
    $copies = array_map(static fn (int $position): array => [
        ...Arr::except($item->getRawOriginal(), 'perimeter_record_key'), 'id' => (string) Str::uuid(),
        'path' => "rules/copy-{$position}.md", 'stable_key' => "rules/copy-{$position}",
    ], range(1, BrainMapService::ITEM_ID_BATCH_SIZE));
    foreach (array_chunk($copies, 100) as $rows) {
        Item::query()->insert($rows);
    }

    $owner = dashboardUser($acme, RoleEnum::Owner);
    $largestBindingCount = 0;
    DB::listen(static function (QueryExecuted $query) use (&$largestBindingCount): void {
        $largestBindingCount = max($largestBindingCount, count($query->bindings));
    });

    $this->actingAs($owner)->withSession([])->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps('overview', fn (Assert $deferred) => $deferred
                ->where('contentStats.items_count', 1001)
                ->where('contentStats.sections_count', 1)
                ->where('areaCounts', [['area' => 'rules', 'name' => null, 'count' => 1001]])
                ->where('sources.0.items_count', 1001)));

    expect($largestBindingCount)->toBeLessThanOrEqual(BrainMapService::ITEM_ID_BATCH_SIZE);
});
