<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainGraphService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{user: User, org: Organisation, item: Item, neighbour: Item}
 */
function graphUiSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Graph Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $source = Source::factory()->create([
        'organisation_id' => $org->id,
    ]);

    $item = Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Root rule',
        'area' => 'rules',
        'path' => 'rules/root.md',
        'stable_key' => 'rules/root',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $neighbour = Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Neighbour note',
        'area' => 'notes',
        'path' => 'notes/neighbour.md',
        'stable_key' => 'notes/neighbour',
        'visibility' => VisibilityEnum::Internal,
    ]);
    ItemLink::factory()->create([
        'from_item_id' => $item->id,
        'to_item_id' => $neighbour->id,
        'organisation_id' => $org->id,
        'target' => $neighbour->stable_key,
        'relation' => 'related',
    ]);

    return compact('user', 'org', 'item', 'neighbour');
}

it('renders a complete small graph with each link once and its link counts', function (): void {
    $seed = graphUiSeed();
    // The same pair linked back is one edge, not two.
    ItemLink::factory()->create([
        'from_item_id' => $seed['neighbour']->id,
        'to_item_id' => $seed['item']->id,
        'organisation_id' => $seed['org']->id,
        'target' => $seed['item']->stable_key,
        'relation' => 'related',
    ]);

    $this->actingAs($seed['user'])
        ->get(route('graph', ['focus' => $seed['item']->stable_key]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/graph')
            ->where('hasPerimeter', true)
            ->where('focus', $seed['item']->stable_key)
            ->has('batch.nodes', 2)
            ->has('batch.edges', 1)
            ->where('batch.nextCursor', null)
            ->where('batch.hasTruncatedEdges', false)
            ->where('batch.nodes', fn ($nodes): bool => collect($nodes)->every(fn (array $node): bool => $node['degree'] === 1)));
});

it('shows area counts and streams visible nodes with links across batches', function (): void {
    // Measure both batches within the same rate-limit window.
    $this->freezeSecond();
    $seed = graphUiSeed();
    $last = Item::factory()->create([
        'id' => 'ffffffff-ffff-7fff-bfff-ffffffffffff',
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'area' => 'decisions',
        'path' => 'decisions/far.md',
        'title' => 'Far 100% decision',
    ]);
    Item::factory()->count(BrainGraphService::NODE_PAGE_SIZE - 2)
        ->sequence(fn (Sequence $sequence): array => ['path' => "notes/filler-{$sequence->index}.md"])
        ->create(['organisation_id' => $seed['org']->id, 'source_id' => $seed['item']->source_id]);
    $looseAsset = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'path' => 'loose.PNG',
        'type' => 'image',
    ]);
    ItemLink::factory()->create([
        'from_item_id' => $looseAsset->id,
        'to_item_id' => $seed['item']->id,
        'organisation_id' => $seed['org']->id,
        'target' => $seed['item']->stable_key,
        'relation' => 'related',
    ]);

    ItemLink::factory()->create([
        'from_item_id' => $last->id,
        'to_item_id' => $seed['item']->id,
        'organisation_id' => $seed['org']->id,
        'target' => $seed['item']->stable_key,
        'relation' => 'related',
    ]);

    $this->actingAs($seed['user']);
    $this->get(route('graph', ['page' => 999]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('batch.nodes', 0)
            ->where('isOverview', true)->where('areaCounts.decisions', 1)
            ->where('areaCounts', fn ($counts): bool => $counts->sum() === 202)->missing('pagination'));

    $scope = ['scope' => $seed['org']->id];
    $maximumBatchQueries = 40;
    DB::enableQueryLog();
    $first = $this->getJson(route('graph.batch', $scope))->assertOk()
        ->assertJsonCount(BrainGraphService::NODE_PAGE_SIZE, 'nodes');
    $firstQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    $second = $this->getJson(route('graph.batch', [...$scope, 'after' => $first->json('nextCursor')]))->assertOk()
        ->assertJsonCount(2, 'nodes')->assertJsonPath('nextCursor', null)
        ->assertJsonFragment(['from' => $seed['item']->id, 'to' => $last->id]);
    $secondQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $firstIds = array_column($first->json('nodes'), 'id');
    $secondIds = array_column($second->json('nodes'), 'id');
    expect($firstIds)->not->toContain($last->id)
        ->and(array_intersect($firstIds, $secondIds))->toBe([])
        ->and($secondIds)->toContain($last->id, $looseAsset->id)
        ->and($firstQueryCount)->toBeLessThanOrEqual($maximumBatchQueries)
        ->and($secondQueryCount)->toBeLessThanOrEqual($maximumBatchQueries)
        ->and($secondQueryCount)->toBeLessThanOrEqual($firstQueryCount);

    $this->get(route('graph', ['focus' => $last->stable_key, 'to' => $seed['item']->stable_key]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('batch.nodes', 4)
        ->where('batch.nodes', fn ($nodes): bool => in_array($last->id, array_column($nodes->all(), 'id'), true)));

    $this->get(route('graph', ['search' => '100%', 'area' => 'decisions']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('batch.nodes', 1)->where('batch.nodes.0.id', $last->id)->where('batch.nextCursor', null));

    ItemLink::query()->where('from_item_id', $looseAsset->id)->delete();
    $this->get(route('graph', ['search' => 'loose']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->has('batch.nodes', 0)->where('batch.nextCursor', null));
});

it('limits graph batches per session and across the user sessions', function (): void {
    $seed = graphUiSeed();
    $this->freezeSecond();
    $url = route('graph.batch', ['scope' => $seed['org']->id]);
    $sessionCookie = config()->string('session.cookie');
    $this->actingAs($seed['user'])->withCookie($sessionCookie, Str::random(40));

    foreach (range(1, 5) as $attempt) {
        $this->getJson($url)->assertOk();
    }

    $this->getJson($url)->assertTooManyRequests()
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '1');

    $secondSessionId = Str::random(40);
    $this->withCookie($sessionCookie, $secondSessionId);
    foreach (range(1, 3) as $attempt) {
        $this->getJson($url)->assertOk();
    }

    $this->getJson($url)->assertTooManyRequests()
        ->assertHeader('X-RateLimit-Limit', '8')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '1');

    $anotherUser = graphUiSeed();
    $this->actingAs($anotherUser['user'])->withCookie($sessionCookie, Str::random(40))
        ->getJson(route('graph.batch', ['scope' => $anotherUser['org']->id]))->assertOk();

    $this->travel(1)->seconds();
    $this->actingAs($seed['user'])->withCookie($sessionCookie, $secondSessionId)
        ->getJson($url)->assertOk();
});

it('changes the graph revision when visible items or open proposals change', function (): void {
    $seed = graphUiSeed();
    $this->actingAs($seed['user']);
    $url = route('graph.revision', ['scope' => $seed['org']->id]);

    $revision = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('revision');
    $this->get(route('graph'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('revision', $revision));
    expect($this->getJson($url)->json('revision'))->toBe($revision);

    $this->travel(1)->minutes();
    $seed['neighbour']->update(['title' => 'Renamed note']);
    $afterEdit = $this->getJson($url)->json('revision');
    expect($afterEdit)->not->toBe($revision);

    Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'proposed_by_principal_id' => Principal::query()->where('user_id', $seed['user']->id)->value('id'),
        'stable_key' => $seed['item']->stable_key,
    ]);
    $afterProposal = $this->getJson($url)->json('revision');
    expect($afterProposal)->not->toBe($afterEdit);

    $seed['neighbour']->delete();
    expect($this->getJson($url)->json('revision'))->not->toBe($afterProposal);

    $other = graphUiSeed();
    $this->getJson(route('graph.revision', ['scope' => $other['org']->id]))->assertConflict();
    $this->getJson(route('graph.revision'))->assertUnprocessable();
});

/**
 * The revision the browser would get for this user's session perimeter.
 *
 * @return Closure(): string
 */
function graphRevisionReader(User $user, string $scopeId): Closure
{
    test()->withoutMiddleware(ThrottleRequests::class);

    return function () use ($user, $scopeId): string {
        return (string) test()->actingAs($user)->getJson(route('graph.revision', ['scope' => $scopeId]))
            ->assertOk()->json('revision');
    };
}

it('changes the graph revision for same-tick edits and link changes only inside the perimeter', function (): void {
    $this->freezeSecond();
    $seed = graphUiSeed();
    $other = graphUiSeed();
    $revision = graphRevisionReader($seed['user'], $seed['org']->id);
    $start = $revision();

    // Out of the perimeter: another organisation's edits, links and proposals leave it alone.
    $other['item']->update(['title' => 'Elsewhere']);
    ItemLink::factory()->create([
        'from_item_id' => $other['neighbour']->id,
        'to_item_id' => $other['item']->id,
        'organisation_id' => $other['org']->id,
        'target' => $other['item']->stable_key,
        'relation' => 'related',
    ]);
    Proposal::factory()->create([
        'organisation_id' => $other['org']->id,
        'proposed_by_principal_id' => Principal::query()->where('user_id', $other['user']->id)->value('id'),
        'stable_key' => $other['item']->stable_key,
    ]);
    expect($revision())->toBe($start);

    // A historical change row with its own visibility is not an input at all.
    ItemChange::query()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'item_id' => $seed['neighbour']->id,
        'kind' => ItemChangeKindEnum::Updated,
        'stable_key' => $seed['neighbour']->stable_key,
        'path' => $seed['neighbour']->path,
        'title' => 'Earlier private title',
        'area' => $seed['neighbour']->area,
        'visibility' => VisibilityEnum::Restricted,
        'status' => $seed['neighbour']->fresh()?->status,
        'changed_at' => now(),
    ]);
    expect($revision())->toBe($start);

    // Same second, same row timestamps: a content edit still moves the marker.
    Item::query()->whereKey($seed['neighbour']->id)->toBase()->update(['content_hash' => str_repeat('a', 64)]);
    $afterEdit = $revision();
    expect($afterEdit)->not->toBe($start);

    // A link between two existing items, added then re-pointed, without editing either item.
    $third = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'area' => 'notes',
        'path' => 'notes/third.md',
    ]);
    $afterItem = $revision();
    $link = ItemLink::factory()->create([
        'from_item_id' => $seed['neighbour']->id,
        'to_item_id' => null,
        'organisation_id' => $seed['org']->id,
        'target' => 'notes/third',
        'relation' => 'related',
    ]);
    // Any link write moves the counter, even one that does not reach the graph yet.
    $afterItem = $revision();
    ItemLink::query()->whereKey($link->id)->toBase()->update(['to_item_id' => $third->id]);
    $afterLink = $revision();
    expect($afterLink)->not->toBe($afterItem);
    ItemLink::query()->whereKey($link->id)->toBase()->update(['to_item_id' => $seed['item']->id]);
    expect($revision())->not->toBe($afterLink);
});

it('binds the graph revision to the readable item set when only permissions change', function (): void {
    $this->freezeSecond();
    $seed = graphUiSeed();
    $member = User::factory()->create();
    createBrainGrant([
        'principal_id' => Principal::factory()->create([
            'organisation_id' => $seed['org']->id,
            'user_id' => $member->id,
            'type' => 'person',
            'name' => $member->name,
        ])->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    $hidden = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'area' => 'notes',
        'path' => 'notes/hidden.md',
        'visibility' => VisibilityEnum::Restricted,
    ]);
    $plain = Item::factory()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'area' => 'notes',
        'path' => 'notes/plain.md',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $revision = graphRevisionReader($member, $seed['org']->id);
    $start = $revision();

    // Swap which unlinked item the member may read: same count and timestamps, different membership.
    Item::query()->whereKey($hidden->id)->toBase()->update(['visibility' => VisibilityEnum::Internal->value]);
    Item::query()->whereKey($plain->id)->toBase()->update(['visibility' => VisibilityEnum::Restricted->value]);

    expect($revision())->not->toBe($start);
});

it('shares the graph request budget between batches and revision checks', function (): void {
    $seed = graphUiSeed();
    $this->freezeSecond();
    $scope = ['scope' => $seed['org']->id];
    $this->actingAs($seed['user'])->withCookie(config()->string('session.cookie'), Str::random(40));

    foreach (range(1, 5) as $attempt) {
        $this->getJson(route($attempt % 2 === 0 ? 'graph.revision' : 'graph.batch', $scope))->assertOk();
    }

    $this->getJson(route('graph.revision', $scope))->assertTooManyRequests();
    $this->getJson(route('graph.batch', $scope))->assertTooManyRequests();
});

it('caps distinct visible links and prioritises links to the focused item', function (): void {
    $seed = graphUiSeed();
    $items = Item::factory()->count(46)->sequence(fn (Sequence $sequence): array => ['path' => "notes/dense-{$sequence->index}.md"])
        ->create(['organisation_id' => $seed['org']->id, 'source_id' => $seed['item']->source_id]);
    $items->push($seed['item']);
    $links = [];
    foreach ($items as $index => $from) {
        foreach ($items->slice($index + 1) as $to) {
            $links[] = [
                'id' => (string) Str::uuid7(),
                'from_item_id' => $from->id,
                'to_item_id' => $to->id,
                'organisation_id' => $seed['org']->id,
                'target' => $to->stable_key,
                'relation' => 'related',
            ];
        }
    }

    foreach (array_chunk($links, 100) as $batch) {
        ItemLink::query()->insert($batch);
    }

    $response = $this->actingAs($seed['user'])
        ->get(route('graph', ['focus' => $seed['item']->stable_key]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('batch.nextCursor', null)->where('batch.hasTruncatedEdges', true)
        ->has('batch.edges', BrainGraphService::EDGE_LIMIT));
    $edges = collect($response->inertiaProps('batch.edges'));
    expect($edges->filter(fn (array $edge): bool => in_array($seed['item']->id, $edge, true)))->toHaveCount(47)
        ->and($edges->unique(fn (array $edge): string => implode(',', $edge)))->toHaveCount(BrainGraphService::EDGE_LIMIT);

    $this->getJson(route('graph.batch', ['scope' => $seed['org']->id]))
        ->assertOk()->assertJsonCount(BrainGraphService::EDGE_LIMIT, 'edges')
        ->assertJsonPath('hasTruncatedEdges', true);
});

it('opens a bounded item view for the selected product', function (): void {
    $seed = graphUiSeed();
    $company = Company::factory()->create(['organisation_id' => $seed['org']->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'inherits_from_parent' => false]);
    $scope = ['organisation_id' => $seed['org']->id, 'company_id' => $company->id, 'product_id' => $product->id];
    $source = Source::factory()->create([...$scope, 'scope_type' => ScopeTypeEnum::Product]);
    $item = Item::factory()->create([...$scope, 'source_id' => $source->id]);

    $this->actingAs($seed['user'])->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => ScopeTypeEnum::Product->value,
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ])->get(route('graph'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('isOverview', false)
            ->where('isWholeBrainBatch', true)->where('scopeId', $product->id)
            ->has('batch.nodes', 1)->where('batch.nodes.0.id', $item->id));
});

it('reauthorizes both endpoints of a link on a later batch', function (): void {
    $seed = graphUiSeed();
    $member = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $seed['org']->id, 'user_id' => $member->id, 'type' => 'person']);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $url = route('graph.batch', ['scope' => $seed['org']->id, 'after' => $seed['item']->id]);
    $this->actingAs($member)->get(route('graph'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('overviewEdges', [['from' => 'area:notes', 'to' => 'area:rules']]));
    $this->actingAs($member)->getJson($url)
        ->assertOk()->assertJsonCount(1, 'nodes')->assertJsonCount(1, 'edges');
    $seed['item']->update(['visibility' => VisibilityEnum::Restricted]);

    $this->get(route('graph'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('overviewEdges', 0));
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'nodes')->assertJsonCount(0, 'edges');
});

it('samples overview links in both directions across early and late areas', function (): void {
    $seed = graphUiSeed();
    $scope = ['organisation_id' => $seed['org']->id, 'source_id' => $seed['item']->source_id];
    Item::factory()->count(BrainGraphService::NODE_PAGE_SIZE)->create([...$scope, 'area' => 'notes']);
    $guides = Item::factory()->create([...$scope, 'area' => 'guides']);
    $lateNote = Item::factory()->create([...$scope, 'area' => 'notes']);
    foreach ([[$lateNote, $guides], [$guides, $seed['item']]] as [$from, $to]) {
        ItemLink::factory()->create([
            'organisation_id' => $seed['org']->id,
            'from_item_id' => $from->id,
            'to_item_id' => $to->id,
            'target' => $to->stable_key,
            'relation' => 'related',
        ]);
    }

    $this->actingAs($seed['user'])->get(route('graph'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('overviewEdges', [
            ['from' => 'area:guides', 'to' => 'area:notes'],
            ['from' => 'area:guides', 'to' => 'area:rules'],
            ['from' => 'area:notes', 'to' => 'area:rules'],
        ]));
});

it('requires authentication for the graph', function (): void {
    $this->get(route('graph'))->assertRedirect();
    $this->getJson(route('graph.batch', ['scope' => (string) Str::uuid7()]))->assertUnauthorized();
    $this->getJson(route('graph.revision', ['scope' => (string) Str::uuid7()]))->assertUnauthorized();
});

it('previews an item for the graph card without leaving the page', function (): void {
    $seed = graphUiSeed();
    $seed['item']->update(['summary' => 'The root of the rules']);

    foreach (range(1, 5) as $position) {
        ItemSection::factory()->create([
            'item_id' => $seed['item']->id,
            'organisation_id' => $seed['org']->id,
            'anchor' => "part-{$position}",
            'heading' => "Part {$position}",
            'level' => 2,
            'position' => $position,
            'body' => "Body {$position}",
            'markdown' => "Body **{$position}**",
        ]);
    }

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $this->actingAs($seed['user'])
            ->getJson(route('graph.preview', ['item' => $seed['item']->stable_key]))
            ->assertOk()
            ->assertJsonPath('summary', 'The root of the rules')
            ->assertJsonCount(4, 'sections')
            ->assertJsonPath('sections.0.heading', 'Part 1')
            ->assertJsonPath('hasMore', true);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $sectionQueries = array_values(array_filter($queries, fn (array $entry): bool => preg_match('/^select .* from ["`]?item_sections["`]?\s/i', $entry['query']) === 1));
    expect($sectionQueries)->toHaveCount(1)
        ->and($sectionQueries[0]['query'])->toEndWith('limit 5');
});

it('does not preview an item outside the perimeter', function (): void {
    $seed = graphUiSeed();
    $other = Item::factory()->create(['stable_key' => 'rules/elsewhere']);

    $this->actingAs($seed['user'])
        ->getJson(route('graph.preview', ['item' => $other->stable_key]))
        ->assertNotFound();
});

it('reads the graph view from the query string', function (): void {
    $seed = graphUiSeed();

    $this->actingAs($seed['user'])
        ->get(route('graph', [
            'focus' => $seed['item']->stable_key,
            'to' => $seed['neighbour']->stable_key,
            'area' => 'rules, notes,,rules',
            'layout' => 'constellations',
            'review' => 'gaps,bogus,proposals',
            'colour' => 'freshness',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('view.review', ['gaps', 'proposals'])
            ->where('view.colour', 'freshness')
            ->where('view.areas', ['rules', 'notes'])
            ->where('view.layout', 'constellations')
            ->where('view.to', $seed['neighbour']->stable_key));
});

it('falls back to the free layout for an unknown one', function (): void {
    $seed = graphUiSeed();

    $this->actingAs($seed['user'])
        ->get(route('graph', ['layout' => 'spiral']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('view.areas', [])
            ->where('view.layout', 'free')
            ->where('view.review', [])
            ->where('view.colour', 'area')
            ->where('view.to', null));
});

it('carries review signals and the last change on each node', function (): void {
    $seed = graphUiSeed();
    $principal = Principal::query()->where('user_id', $seed['user']->id)->firstOrFail();

    Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'proposed_by_principal_id' => $principal->id,
        'stable_key' => $seed['item']->stable_key,
    ]);
    Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'proposed_by_principal_id' => $principal->id,
        'stable_key' => $seed['item']->stable_key,
        'status' => ProposalStatusEnum::Rejected,
    ]);
    GapReport::query()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => 'organisation',
        'scope_id' => $seed['org']->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Neighbour lacks an example',
        'reported_by_principal_id' => $principal->id,
        'related' => [[
            'item' => $seed['neighbour']->id,
            'stable_key' => $seed['neighbour']->stable_key,
            'path' => $seed['neighbour']->path,
            'title' => $seed['neighbour']->title,
            'anchor' => null,
        ]],
    ]);
    ItemChange::query()->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'item_id' => $seed['item']->id,
        'kind' => ItemChangeKindEnum::Updated,
        'stable_key' => $seed['item']->stable_key,
        'path' => $seed['item']->path,
        'title' => $seed['item']->title,
        'area' => $seed['item']->area,
        'visibility' => $seed['item']->visibility,
        'status' => $seed['item']->fresh()?->status,
        'changed_at' => '2026-11-10 09:30:00',
    ]);

    $this->actingAs($seed['user'])
        ->getJson(route('graph.batch', ['scope' => $seed['org']->id]))
        ->assertOk()
        ->assertJson(fn ($payload) => $payload
            ->where('nodes', function ($nodes) use ($seed): bool {
                $byKey = collect($nodes)->keyBy('stable_key');
                $item = $byKey[$seed['item']->stable_key];
                $neighbour = $byKey[$seed['neighbour']->stable_key];

                return $item['open_proposals'] === 1
                    && $item['open_gaps'] === 0
                    && str_starts_with((string) $item['changed_at'], '2026-11-10T09:30:00')
                    && $neighbour['open_proposals'] === 0
                    && $neighbour['open_gaps'] === 1
                    && $neighbour['changed_at'] !== null;
            })->etc());
});
