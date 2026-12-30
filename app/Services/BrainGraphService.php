<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Readers\AssetReader;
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
     * Read one page before resolving edges and node details. A focused view puts both endpoints
     * and their immediate neighbourhood first so deep links work on large graphs.
     *
     * @param  list<string>  $areas
     * @return array{nodes: list<array{id: string, title: string, stable_key: string, area: string, status: string, degree: int, open_proposals: int, open_gaps: int, changed_at: string|null}>, edges: list<array{from: string, to: string}>, pagination: array{previous: ?string, next: ?string}, hasTruncatedNodes: bool, hasTruncatedEdges: bool}
     */
    public function page(PerimeterData $perimeter, string $focus, string $to, array $areas, string $search): array
    {
        $visible = $this->visibleItems($perimeter);
        $itemsQuery = clone $visible;
        $this->excludeLooseAssets($itemsQuery, $visible);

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

        if ($endpointIds !== []) {
            $endpoints = [$endpointIds[0], $endpointIds[1] ?? $endpointIds[0]];
            $itemsQuery->orderByRaw(
                'case when items.id in (?, ?) then 0
                    when exists (select 1 from item_links where from_item_id = items.id and to_item_id in (?, ?))
                      or exists (select 1 from item_links where to_item_id = items.id and from_item_id in (?, ?))
                    then 1 else 2 end',
                [...$endpoints, ...$endpoints, ...$endpoints],
            );
        }

        $page = $itemsQuery->orderBy('items.id')->simplePaginate(
            self::NODE_PAGE_SIZE,
            ['items.id', 'items.title', 'items.stable_key', 'items.area', 'items.status', 'items.created_at'],
        )->withQueryString();
        $items = $page->getCollection();
        $itemIds = array_values($items->map(static fn (Item $item): string => $item->id)->all());
        $edgeRows = $this->edges($itemIds, $endpointIds);
        $edges = array_slice($edgeRows, 0, self::EDGE_LIMIT);
        $degrees = array_count_values([...array_column($edges, 'from'), ...array_column($edges, 'to')]);

        $stableKeys = array_values($items->map(static fn (Item $item): string => $item->stable_key)->unique()->all());
        $proposalsByKey = $this->openProposalsByKey($perimeter, $stableKeys);
        $gapsById = $perimeter->role !== RoleEnum::Owner || $itemIds === []
            ? []
            : app(GapReportQueryService::class)->openCountsForGraphItems($perimeter, $itemIds);
        $changedAt = ItemChange::query()->useWritePdo()->whereIn('item_id', $itemIds)->groupBy('item_id')
            ->selectRaw('item_id, max(changed_at) as last_changed_at')->pluck('last_changed_at', 'item_id');

        return [
            'nodes' => array_values($items->map(static fn (Item $item): array => [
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
            'edges' => $edges,
            'pagination' => ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'hasTruncatedNodes' => ! $page->onFirstPage() || $page->hasMorePages(),
            'hasTruncatedEdges' => count($edgeRows) > self::EDGE_LIMIT,
        ];
    }

    /** @return list<string> Area filters are limited to keys with visible items. */
    public function areas(PerimeterData $perimeter): array
    {
        return array_values($this->visibleItems($perimeter)->select('items.area')->distinct()->orderBy('items.area')
            ->limit(self::NODE_PAGE_SIZE)->get()->map(static fn (Item $item): string => $item->area)->all());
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
     * @return list<array{from: string, to: string}>
     */
    private function edges(array $itemIds, array $endpointIds): array
    {
        $links = ItemLink::query()->whereIn('from_item_id', $itemIds)->whereIn('to_item_id', $itemIds)
            ->whereColumn('from_item_id', '<>', 'to_item_id')->toBase();
        $pairs = $links
            ->selectRaw('case when from_item_id < to_item_id then from_item_id else to_item_id end as first_item')
            ->selectRaw('case when from_item_id < to_item_id then to_item_id else from_item_id end as second_item')
            ->distinct();
        $edges = (new ItemLink)->getConnection()->query()->useWritePdo()->fromSub($pairs, 'pairs');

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
