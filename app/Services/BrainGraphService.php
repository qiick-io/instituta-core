<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Readers\AssetReader;
use App\Data\GraphBatchData;
use App\Enums\ProposalStatusEnum;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\Proposal;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Bounded graph reads for the web UI. The public MCP and REST graph answers one item at a time.
 */
final class BrainGraphService
{
    public const int NODE_PAGE_SIZE = 200;

    public const int EDGE_LIMIT = 1000;

    public const int NEIGHBOUR_LIMIT = 24;

    /**
     * Start with the requested filters or the visible neighbourhood of the linked endpoints.
     *
     * @param  list<string>  $areas
     */
    public function focusedBatch(PerimeterData $perimeter, string $focus, string $to, array $areas, string $search): GraphBatchData
    {
        $visible = $this->visibleItems($perimeter);
        $itemsQuery = $this->graphItems($visible);

        if ($areas !== []) {
            $itemsQuery->whereIn('items.area', $areas);
        }

        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $itemsQuery->where(fn (Builder $matching) => $matching
                ->whereRaw("lower(items.title) like lower(?) escape '!'", [$pattern])
                ->orWhereRaw("lower(items.stable_key) like lower(?) escape '!'", [$pattern]));
        }

        $endpointIds = [];
        foreach (array_unique([$focus, $to]) as $key) {
            if ($key !== '') {
                $id = (clone $visible)->where('items.stable_key', $key)->orderBy('items.id')->value('items.id');
                if (is_string($id)) {
                    $endpointIds[] = $id;
                }
            }
        }

        if ($focus !== '' || $to !== '') {
            if ($endpointIds === []) {
                return new GraphBatchData;
            }

            $endpoints = [$endpointIds[0], $endpointIds[1] ?? $endpointIds[0]];
            $itemsQuery->where(fn (Builder $neighbourhood) => $neighbourhood
                ->whereIn('items.id', $endpointIds)
                ->orWhereIn('items.id', $this->linkedItemIds($endpoints[0]))
                ->orWhereIn('items.id', $this->linkedItemIds($endpoints[1])))
                ->orderByRaw('case when items.id in (?, ?) then 0 else 1 end', $endpoints);
        }

        return $this->readBatch($perimeter, $itemsQuery, $endpointIds);
    }

    /**
     * Keyset order makes each link belong to the batch containing its later endpoint.
     * Both endpoints are authorized on this request, including those from previous batches.
     */
    public function streamBatch(PerimeterData $perimeter, ?string $after): GraphBatchData
    {
        $visible = $this->visibleItems($perimeter);
        $itemsQuery = $this->graphItems($visible);

        if ($after !== null) {
            $itemsQuery->where('items.id', '>', $after);
        }

        return $this->readBatch($perimeter, $itemsQuery, earlierItems: $after === null ? null : $visible);
    }

    /**
     * @param  Builder<Item>  $visible
     * @return Builder<Item>
     */
    private function graphItems(Builder $visible): Builder
    {
        $items = clone $visible;
        $this->excludeLooseAssets($items, $visible);

        return $items;
    }

    /**
     * @param  Builder<Item>  $itemsQuery
     * @param  list<string>  $endpointIds
     * @param  Builder<Item>|null  $earlierItems
     */
    private function readBatch(PerimeterData $perimeter, Builder $itemsQuery, array $endpointIds = [], ?Builder $earlierItems = null): GraphBatchData
    {
        $items = $itemsQuery->orderBy('items.id')->limit(self::NODE_PAGE_SIZE + 1)
            ->get(['items.id', 'items.title', 'items.stable_key', 'items.area', 'items.status', 'items.created_at']);
        $hasMore = $items->count() > self::NODE_PAGE_SIZE;
        $items = $items->take(self::NODE_PAGE_SIZE);
        if ($items->isEmpty()) {
            return new GraphBatchData;
        }

        $itemIds = array_values($items->map(static fn (Item $item): string => $item->id)->all());
        $edgeRows = $this->edges($itemIds, $endpointIds, $earlierItems);
        $edges = array_slice($edgeRows, 0, self::EDGE_LIMIT);
        $degrees = array_count_values([...array_column($edges, 'from'), ...array_column($edges, 'to')]);

        $stableKeys = array_values($items->map(static fn (Item $item): string => $item->stable_key)->unique()->all());
        $proposalsByKey = $this->openProposalsByKey($perimeter, $stableKeys);
        $gapsById = $perimeter->role !== RoleEnum::Owner || $itemIds === []
            ? []
            : app(GapReportQueryService::class)->openCountsForGraphItems($perimeter, $itemIds);
        $changedAt = ItemChange::query()->useWritePdo()->whereIn('item_id', $itemIds)->groupBy('item_id')
            ->selectRaw('item_id, max(changed_at) as last_changed_at')->pluck('last_changed_at', 'item_id');

        return new GraphBatchData(
            nodes: array_values($items->map(static fn (Item $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'stable_key' => $item->stable_key,
                'area' => $item->area,
                'status' => $item->status->value,
                'degree' => $degrees[$item->id] ?? 0,
                'open_proposals' => $proposalsByKey[$item->stable_key] ?? 0,
                'open_gaps' => $gapsById[$item->id] ?? 0,
                'changed_at' => $changedAt->has($item->id)
                    ? Carbon::parse((string) $changedAt[$item->id])->toIso8601String()
                    : $item->created_at?->toIso8601String(),
            ])->all()),
            edges: $edges,
            nextCursor: $hasMore ? $items->last()->id : null,
            hasTruncatedEdges: count($edgeRows) > self::EDGE_LIMIT,
        );
    }

    /**
     * A bounded marker of what the stream would return, read only inside the perimeter, so
     * changes elsewhere leave it alone. Every sync and native publish appends an item change,
     * so its count moves even for edits within one timestamp tick. Links count separately
     * because link resolution can point an edge at another item without editing either one.
     * shortcut: open gap counts on owner nodes are not covered, and a link re-pointed between two
     * existing items within the same second as the previous link write can go unnoticed; add a
     * perimeter change counter if either matters.
     */
    public function revision(PerimeterData $perimeter): string
    {
        $visible = $this->visibleItems($perimeter);
        // Loose-asset filtering is left out of the ID lists: it only decides what the stream
        // draws, and nesting it three times overflows SQLite's parser.
        $ids = (clone $visible)->select('items.id');
        $itemMarker = $this->graphItems($visible)->toBase()
            ->selectRaw('count(*) as item_count, max(items.updated_at) as last_updated_at')->first();
        $changeMarker = ItemChange::query()->useWritePdo()->whereIn('item_id', clone $ids)->toBase()
            ->selectRaw('count(*) as change_count, max(changed_at) as last_changed_at')->first();
        $linkMarker = ItemLink::query()->useWritePdo()->whereColumn('from_item_id', '<>', 'to_item_id')
            ->whereIn('from_item_id', clone $ids)->whereIn('to_item_id', $ids)->toBase()
            ->selectRaw('count(*) as link_count, count(distinct to_item_id) as target_count, max(updated_at) as last_updated_at')
            ->first();
        $proposalMarker = Proposal::query()->visibleIn($perimeter)->where('status', ProposalStatusEnum::Open)->toBase()
            ->selectRaw('count(*) as proposal_count, max(updated_at) as last_updated_at')->first();

        return hash('xxh128', (string) json_encode([$itemMarker, $changeMarker, $linkMarker, $proposalMarker]));
    }

    /** @return array<string, int> Area counts use the same eligibility as the item stream. */
    public function countsByArea(PerimeterData $perimeter): array
    {
        return $this->graphItems($this->visibleItems($perimeter))->groupBy('items.area')->orderBy('items.area')
            ->selectRaw('items.area, count(*) as item_count')->toBase()->pluck('item_count', 'area')
            ->map(static fn (mixed $count): int => (int) $count)->all();
    }

    /**
     * Sample up to one item page, taking one visible item per area before starting the next
     * round. Links in either direction can contribute up to EDGE_LIMIT distinct area pairs.
     *
     * @return list<array{from: string, to: string}>
     */
    public function overviewEdges(PerimeterData $perimeter): array
    {
        $visible = $this->visibleItems($perimeter);
        $ranked = (clone $visible)->select('items.id')
            ->selectRaw('row_number() over (partition by items.area order by items.id) as area_position');
        $sampleIds = $visible->getQuery()->newQuery()->useWritePdo()
            ->fromSub($ranked->toBase(), 'ranked_items')
            ->orderBy('area_position')->orderBy('id')->limit(self::NODE_PAGE_SIZE)->pluck('id');

        if ($sampleIds->isEmpty()) {
            return [];
        }

        $visibleIds = $visible->select('items.id');

        return array_values(ItemLink::query()->useWritePdo()->toBase()
            ->join('items as from_items', 'from_items.id', '=', 'item_links.from_item_id')
            ->join('items as to_items', 'to_items.id', '=', 'item_links.to_item_id')
            ->where(fn (QueryBuilder $incident) => $incident
                ->whereIn('item_links.from_item_id', $sampleIds)
                ->orWhereIn('item_links.to_item_id', $sampleIds))
            ->whereIn('item_links.from_item_id', $visibleIds)
            ->whereIn('item_links.to_item_id', $visibleIds)
            ->whereColumn('from_items.area', '<>', 'to_items.area')
            ->selectRaw('case when from_items.area < to_items.area then from_items.area else to_items.area end as first_area')
            ->selectRaw('case when from_items.area < to_items.area then to_items.area else from_items.area end as second_area')
            ->distinct()->orderBy('first_area')->orderBy('second_area')->limit(self::EDGE_LIMIT)
            ->get()->map(static fn (\stdClass $link): array => [
                'from' => 'area:'.(string) $link->first_area,
                'to' => 'area:'.(string) $link->second_area,
            ])->all());
    }

    /**
     * Resolve links in both directions from the explorer's authorized item (#289). Read one
     * extra visible item to distinguish a complete list from a capped list.
     *
     * @return array{neighbours: list<array{id: string, title: string, stable_key: string, area: string}>, hasMore: bool}
     */
    public function neighbours(PerimeterData $perimeter, Item $item): array
    {
        $items = $this->visibleItems($perimeter)->whereKeyNot($item->id)
            ->whereIn('items.id', $this->linkedItemIds($item->id))
            ->orderByRaw('lower(items.title)')->orderBy('items.id')->limit(self::NEIGHBOUR_LIMIT + 1)
            ->get(['items.id', 'items.title', 'items.stable_key', 'items.area']);

        return [
            'neighbours' => array_values($items->take(self::NEIGHBOUR_LIMIT)->map(static fn (Item $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'stable_key' => $item->stable_key,
                'area' => $item->area,
            ])->all()),
            'hasMore' => $items->count() > self::NEIGHBOUR_LIMIT,
        ];
    }

    /** @return Builder<Item> */
    private function visibleItems(PerimeterData $perimeter): Builder
    {
        return app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true);
    }

    /**
     * Keep an asset only if it links to or is linked from another item in the perimeter (#311).
     * This must run before paging so loose assets do not take up slots or trigger truncation.
     *
     * @param  Builder<Item>  $items
     * @param  Builder<Item>  $visible
     */
    private function excludeLooseAssets(Builder $items, Builder $visible): void
    {
        $visibleIds = (clone $visible)->select('items.id');
        $items->where(function (Builder $eligible) use ($visibleIds): void {
            $eligible->whereNotIn('items.type', ['image', 'document', 'file'])
                ->orWhere(function (Builder $nonAssets): void {
                    foreach (AssetReader::extensions() as $extension) {
                        $nonAssets->whereRaw('lower(items.path) not like ?', ['%.'.$extension]);
                    }
                })
                ->orWhereExists(ItemLink::query()->whereColumn('from_item_id', 'items.id')
                    ->whereColumn('to_item_id', '<>', 'items.id')->whereIn('to_item_id', clone $visibleIds))
                ->orWhereExists(ItemLink::query()->whereColumn('to_item_id', 'items.id')
                    ->whereColumn('from_item_id', '<>', 'items.id')->whereIn('from_item_id', $visibleIds));
        });
    }

    /** The union is used as a membership test, so duplicate link records need no PHP work. */
    private function linkedItemIds(string $itemId): QueryBuilder
    {
        return ItemLink::query()->select('to_item_id')->whereNotNull('to_item_id')->where('from_item_id', $itemId)->toBase()
            ->unionAll(ItemLink::query()->select('from_item_id')->where('to_item_id', $itemId)->toBase());
    }

    /**
     * Canonicalise pairs in SQL so reverse links and multiple relations do not consume the cap.
     *
     * @param  list<string>  $itemIds
     * @param  list<string>  $endpointIds
     * @param  Builder<Item>|null  $earlierItems
     * @return list<array{from: string, to: string}>
     */
    private function edges(array $itemIds, array $endpointIds, ?Builder $earlierItems): array
    {
        $links = ItemLink::query()->whereColumn('from_item_id', '<>', 'to_item_id')->toBase();
        if ($earlierItems === null) {
            $links->whereIn('from_item_id', $itemIds)->whereIn('to_item_id', $itemIds);
        } else {
            $links->where(fn (QueryBuilder $incident) => $incident
                ->whereIn('from_item_id', $itemIds)->orWhereIn('to_item_id', $itemIds));
        }

        $pairs = $links
            ->selectRaw('case when from_item_id < to_item_id then from_item_id else to_item_id end as first_item')
            ->selectRaw('case when from_item_id < to_item_id then to_item_id else from_item_id end as second_item')
            ->distinct();
        $edges = (new ItemLink)->getConnection()->query()->useWritePdo()->fromSub($pairs, 'pairs');

        if ($earlierItems !== null) {
            $edges->whereIn('second_item', $itemIds)->whereIn('first_item', $earlierItems->select('items.id'));
        }

        if ($endpointIds !== []) {
            $endpoints = [$endpointIds[0], $endpointIds[1] ?? $endpointIds[0]];
            $edges->orderByRaw('case when first_item in (?, ?) or second_item in (?, ?) then 0 else 1 end', [...$endpoints, ...$endpoints]);
        }

        return array_values($edges->orderBy('first_item')->orderBy('second_item')->limit(self::EDGE_LIMIT + 1)->get()
            ->map(static fn (\stdClass $edge): array => ['from' => (string) $edge->first_item, 'to' => (string) $edge->second_item])->all());
    }

    /**
     * @param  list<string>  $stableKeys
     * @return array<string, int>
     */
    private function openProposalsByKey(PerimeterData $perimeter, array $stableKeys): array
    {
        return Proposal::query()->visibleIn($perimeter)->where('status', ProposalStatusEnum::Open)
            ->whereIn('stable_key', $stableKeys)->groupBy('stable_key')
            ->selectRaw('stable_key, count(*) as open_count')->pluck('open_count', 'stable_key')
            ->map(static fn (mixed $total): int => (int) $total)->all();
    }
}
