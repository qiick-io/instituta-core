<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainGraphService;
use Illuminate\Database\Eloquent\Factories\Sequence;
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
            ->has('nodes', 2)
            ->has('edges', 1)
            ->where('hasTruncatedNodes', false)
            ->where('hasTruncatedEdges', false)
            ->where('nodes', fn ($nodes): bool => collect($nodes)->every(fn (array $node): bool => $node['degree'] === 1)));
});

it('pages visible nodes, keeps focus reachable and applies search before the cap', function (): void {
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

    $this->actingAs($seed['user']);
    $first = $this->get(route('graph'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('nodes', BrainGraphService::NODE_PAGE_SIZE)
            ->where('hasTruncatedNodes', true)->where('pagination.previous', null));
    $firstIds = array_column($first->inertiaProps('nodes'), 'id');
    expect($firstIds)->not->toContain($last->id);

    $second = $this->get((string) $first->inertiaProps('pagination.next'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('nodes', 2)
            ->where('hasTruncatedNodes', true)->where('pagination.next', null));
    $secondIds = array_column($second->inertiaProps('nodes'), 'id');
    expect(array_intersect($firstIds, $secondIds))->toBe([])
        ->and([...$firstIds, ...$secondIds])->toContain($last->id, $looseAsset->id);

    $this->get(route('graph', ['focus' => $last->stable_key, 'to' => $seed['item']->stable_key]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('nodes', fn ($nodes): bool => in_array($last->id, array_column($nodes->all(), 'id'), true)));

    $this->get(route('graph', ['search' => '100%', 'area' => 'decisions']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('nodes', 1)->where('nodes.0.id', $last->id)->where('hasTruncatedNodes', false));

    ItemLink::query()->where('from_item_id', $looseAsset->id)->delete();
    $this->get(route('graph', ['search' => 'loose']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->has('nodes', 0)->where('hasTruncatedNodes', false));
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
        ->where('hasTruncatedNodes', false)->where('hasTruncatedEdges', true)
        ->has('edges', BrainGraphService::EDGE_LIMIT));
    $edges = collect($response->inertiaProps('edges'));
    expect($edges->filter(fn (array $edge): bool => in_array($seed['item']->id, $edge, true)))->toHaveCount(47)
        ->and($edges->unique(fn (array $edge): string => implode(',', $edge)))->toHaveCount(BrainGraphService::EDGE_LIMIT);
});

it('requires authentication for the graph', function (): void {
    $this->get(route('graph'))->assertRedirect();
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
        ->get(route('graph'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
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
            }));
});
