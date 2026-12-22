<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Readers\AssetReader;
use App\Data\GraphViewData;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The brain graph of the web UI (#254). MCP and REST keep their neighbours-only graph
 * (`instituta_graph`), which answers one item at a time. The page payload is bounded: it starts
 * from a focused node or a filter, never from the whole visible collection.
 */
final class BrainGraphService
{
    /** Nodes returned on the first graph paint. */
    public const int NODE_CAP = 200;

    /**
     * A bounded graph of the perimeter: nodes, the links among them, and how many items match.
     *
     * @return array{nodes: list<array{id: string, title: string, stable_key: string, area: string, status: string, degree: int, open_proposals: int, open_gaps: int, changed_at: string|null}>, edges: list<array{from: string, to: string}>, node_total: int, node_cap: int}
     */
    public function bounded(PerimeterData $perimeter, GraphViewData $view): array
    {
        $matching = $this->matchingItems($perimeter, $view);
        $nodeTotal = (clone $matching)->count();
        $items = $this->startingItems($perimeter, $view, $matching);

        return $this->hydrate($perimeter, $items, $nodeTotal);
    }

    /**
     * Linked neighbours of one authorized item, merged into the current graph on demand.
     *
     * @param  list<string>  $alreadyShownIds
     * @return array{nodes: list<array{id: string, title: string, stable_key: string, area: string, status: string, degree: int, open_proposals: int, open_gaps: int, changed_at: string|null}>, edges: list<array{from: string, to: string}>}
     */
    public function expand(PerimeterData $perimeter, Item $item, array $alreadyShownIds): array
    {
        $neighbourIds = ItemLink::query()->where('from_item_id', $item->id)->whereNotNull('to_item_id')->select('to_item_id')
            ->unionAll(ItemLink::query()->where('to_item_id', $item->id)->select('from_item_id'));

        $shown = array_fill_keys($alreadyShownIds, true);
        $columns = ['id', 'organisation_id', 'title', 'stable_key', 'area', 'status', 'created_at', 'path', 'type'];
        $neighbours = Item::query()
            ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
            ->whereIn('id', $neighbourIds)
            ->orderBy('path')
            ->orderBy('id')
            ->limit(self::NODE_CAP)
            ->get($columns);
        $fresh = $neighbours->reject(static fn (Item $candidate): bool => isset($shown[$candidate->id]))->values();
        $alreadyShown = $alreadyShownIds === []
            ? collect()
            : Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->whereIn('id', $alreadyShownIds)->get($columns);
        $hydrated = $this->hydrate($perimeter, $fresh->concat($alreadyShown)->unique('id')->values(), $fresh->count());
        $freshIds = array_fill_keys($fresh->pluck('id')->all(), true);

        return [
            'nodes' => array_values(array_filter(
                $hydrated['nodes'],
                static fn (array $node): bool => isset($freshIds[$node['id']]),
            )),
            'edges' => $hydrated['edges'],
        ];
    }

    /**
     * Resolve links in both directions from the explorer's authorized item (#289).
     *
     * @return list<array{id: string, title: string, stable_key: string, area: string}>
     */
    public function neighbours(PerimeterData $perimeter, Item $item): array
    {
        $neighbourIds = ItemLink::query()->where('from_item_id', $item->id)->whereNotNull('to_item_id')->select('to_item_id')
            ->unionAll(ItemLink::query()->where('to_item_id', $item->id)->select('from_item_id'));

        return array_values(Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->whereKeyNot($item->id)->whereIn('id', $neighbourIds)
            ->get(['id', 'title', 'stable_key', 'area'])
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->take(24)
            ->map(static fn (Item $item): array => [
                'id' => (string) $item->id,
                'title' => $item->title,
                'stable_key' => $item->stable_key,
                'area' => $item->area,
            ])
            ->all());
    }

    /**
     * Items that match the graph view, before the node cap.
     *
     * @return Builder<Item>
     */
    private function matchingItems(PerimeterData $perimeter, GraphViewData $view): Builder
    {
        $query = Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true);

        if ($view->areas !== []) {
            $query->whereIn('area', $view->areas);
        }

        if ($view->search !== '') {
            $query->where(function (Builder $matching) use ($view): void {
                $matching->whereLike('title', '%'.$view->search.'%')
                    ->orWhereLike('path', '%'.$view->search.'%')
                    ->orWhereLike('stable_key', '%'.$view->search.'%');
            });
        }

        if (in_array('proposals', $view->review, true) || in_array('gaps', $view->review, true)) {
            $reviewKeys = $this->reviewStableKeys($perimeter, $view->review);
            $query->whereIn('stable_key', $reviewKeys === [] ? [''] : $reviewKeys);
        }

        return $query;
    }

    /**
     * @param  Builder<Item>  $matching
     * @return Collection<int, Item>
     */
    private function startingItems(PerimeterData $perimeter, GraphViewData $view, Builder $matching): Collection
    {
        $columns = ['id', 'organisation_id', 'title', 'stable_key', 'area', 'status', 'created_at', 'path', 'type'];

        if ($view->focus !== null) {
            $focus = (clone $matching)->where('stable_key', $view->focus)->first($columns)
                ?? Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->where('stable_key', $view->focus)->first($columns);

            if ($focus instanceof Item) {
                $ids = [$focus->id => true];
                $this->collectNeighbourIds($perimeter, [$focus->id], $ids);

                if ($view->to !== null) {
                    foreach ($this->pathItemIds($perimeter, $focus, $view->to) as $pathItemId) {
                        $ids[$pathItemId] = true;
                    }
                }

                return Item::query()
                    ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
                    ->whereIn('id', array_keys($ids))
                    ->orderBy('path')
                    ->orderBy('id')
                    ->limit(self::NODE_CAP)
                    ->get($columns);
            }
        }

        return (clone $matching)
            ->orderBy('path')
            ->orderBy('id')
            ->limit(self::NODE_CAP)
            ->get($columns);
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return array{nodes: list<array{id: string, title: string, stable_key: string, area: string, status: string, degree: int, open_proposals: int, open_gaps: int, changed_at: string|null}>, edges: list<array{from: string, to: string}>, node_total: int, node_cap: int}
     */
    private function hydrate(PerimeterData $perimeter, Collection $items, int $nodeTotal): array
    {
        $items = $items->keyBy('id');
        $itemIds = $items->keys()->all();
        $organisationId = $items->first()?->organisation_id;
        $edges = [];
        $degrees = [];

        if ($itemIds !== []) {
            $links = ItemLink::query()
                ->whereIn('from_item_id', $itemIds)
                ->whereIn('to_item_id', $itemIds)
                ->whereNotNull('to_item_id')
                ->get(['from_item_id', 'to_item_id']);

            foreach ($links as $link) {
                $from = (string) $link->from_item_id;
                $to = (string) $link->to_item_id;

                if ($from === $to || ! $items->has($from) || ! $items->has($to)) {
                    continue;
                }

                $pairKey = strcmp($from, $to) < 0 ? $from.'|'.$to : $to.'|'.$from;

                if (isset($edges[$pairKey])) {
                    continue;
                }

                $edges[$pairKey] = ['from' => $from, 'to' => $to];
                $degrees[$from] = ($degrees[$from] ?? 0) + 1;
                $degrees[$to] = ($degrees[$to] ?? 0) + 1;
            }
        }

        $stableKeys = array_values($items->map(static fn (Item $item): string => $item->stable_key)->all());
        $proposalsByKey = $this->openProposalsByKey($perimeter, $stableKeys);
        $items = $items->reject(static fn (Item $item): bool => in_array($item->type, ['image', 'document', 'file'], true)
            && AssetReader::mimeType($item->path) !== null
            && ($degrees[$item->id] ?? 0) === 0);
        $gapsByKey = $this->openGapsByKey($perimeter, $stableKeys);
        $changedAt = $itemIds === []
            ? collect()
            : ItemChange::query()
                ->where('organisation_id', $organisationId)
                ->whereIn('item_id', $itemIds)
                ->groupBy('item_id')
                ->selectRaw('item_id, max(changed_at) as last_changed_at')
                ->pluck('last_changed_at', 'item_id');

        return [
            'nodes' => array_values($items->map(static fn (Item $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'stable_key' => $item->stable_key,
                'area' => $item->area,
                'status' => $item->status->value,
                'degree' => $degrees[$item->id] ?? 0,
                'open_proposals' => $proposalsByKey[$item->stable_key] ?? 0,
                'open_gaps' => $gapsByKey[$item->stable_key] ?? 0,
                'changed_at' => $changedAt->has($item->id)
                    ? Carbon::parse((string) $changedAt[$item->id])->toIso8601String()
                    : $item->created_at?->toIso8601String(),
            ])->all()),
            'edges' => array_values($edges),
            'node_total' => $nodeTotal,
            'node_cap' => self::NODE_CAP,
        ];
    }

    /**
     * @param  list<string>  $fromIds
     * @param  array<string, true>  $ids
     */
    private function collectNeighbourIds(PerimeterData $perimeter, array $fromIds, array &$ids): void
    {
        if ($fromIds === []) {
            return;
        }

        $neighbourIds = ItemLink::query()->whereIn('from_item_id', $fromIds)->whereNotNull('to_item_id')->pluck('to_item_id')
            ->merge(ItemLink::query()->whereIn('to_item_id', $fromIds)->pluck('from_item_id'))
            ->unique()
            ->all();

        $visible = Item::query()
            ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
            ->whereIn('id', $neighbourIds)
            ->orderBy('path')
            ->limit(self::NODE_CAP)
            ->pluck('id');

        foreach ($visible as $neighbourId) {
            if (count($ids) >= self::NODE_CAP) {
                return;
            }

            $ids[(string) $neighbourId] = true;
        }
    }

    /**
     * Item ids on a shortest visible path from `$from` to the item keyed `$toKey`.
     *
     * @return list<string>
     */
    private function pathItemIds(PerimeterData $perimeter, Item $from, string $toKey): array
    {
        $target = Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->where('stable_key', $toKey)->first(['id']);

        if ($target === null || $target->id === $from->id) {
            return $target === null ? [] : [$target->id];
        }

        $parents = [$from->id => null];
        $frontier = [$from->id];

        while ($frontier !== [] && count($parents) < self::NODE_CAP) {
            $links = ItemLink::query()
                ->where(function ($query) use ($frontier): void {
                    $query->whereIn('from_item_id', $frontier)->orWhereIn('to_item_id', $frontier);
                })
                ->whereNotNull('to_item_id')
                ->get(['from_item_id', 'to_item_id']);
            $discovered = [];

            foreach ($links as $link) {
                $left = (string) $link->from_item_id;
                $right = (string) $link->to_item_id;

                foreach ([[$left, $right], [$right, $left]] as [$origin, $destination]) {
                    if (! in_array($origin, $frontier, true) || array_key_exists($destination, $parents)) {
                        continue;
                    }

                    $discovered[] = $destination;
                    $parents[$destination] = $origin;
                }
            }

            $visible = Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->whereIn('id', $discovered)->pluck('id')->all();
            $frontier = [];

            foreach ($visible as $visibleId) {
                $frontier[] = (string) $visibleId;

                if ((string) $visibleId === $target->id) {
                    $path = [];
                    $cursor = $target->id;

                    while ($cursor !== null) {
                        $path[] = $cursor;
                        $cursor = $parents[$cursor] ?? null;
                    }

                    return $path;
                }
            }
        }

        return [$from->id, $target->id];
    }

    /**
     * @param  list<string>  $review
     * @return list<string>
     */
    private function reviewStableKeys(PerimeterData $perimeter, array $review): array
    {
        $keys = [];

        if (in_array('proposals', $review, true)) {
            foreach (Proposal::query()->visibleIn($perimeter)->where('status', ProposalStatusEnum::Open)->pluck('stable_key') as $stableKey) {
                $keys[(string) $stableKey] = true;
            }
        }

        if (in_array('gaps', $review, true) && $perimeter->role === RoleEnum::Owner) {
            foreach (app(GapReportQueryService::class)->visibleIn($perimeter, GapReport::query()->where('status', GapReportStatusEnum::Open)) as $gap) {
                foreach (collect($gap->related ?? [])->pluck('stable_key')->unique() as $stableKey) {
                    $keys[(string) $stableKey] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * Open proposals in the perimeter's scope, counted per target stable key.
     *
     * @param  list<string>  $stableKeys
     * @return array<string, int>
     */
    private function openProposalsByKey(PerimeterData $perimeter, array $stableKeys): array
    {
        if ($stableKeys === []) {
            return [];
        }

        $counts = [];

        foreach (Proposal::query()
            ->visibleIn($perimeter)
            ->where('status', ProposalStatusEnum::Open)
            ->whereIn('stable_key', $stableKeys)
            ->pluck('stable_key') as $stableKey) {
            $counts[(string) $stableKey] = ($counts[(string) $stableKey] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Open gap reports in the perimeter's scope, counted per item they name; owners only, as in
     * the Review tabs (#255).
     *
     * @param  list<string>  $stableKeys
     * @return array<string, int>
     */
    private function openGapsByKey(PerimeterData $perimeter, array $stableKeys): array
    {
        if ($perimeter->role !== RoleEnum::Owner || $stableKeys === []) {
            return [];
        }

        $allowed = array_fill_keys($stableKeys, true);
        $counts = [];

        foreach (app(GapReportQueryService::class)->visibleIn($perimeter, GapReport::query()->where('status', GapReportStatusEnum::Open)) as $gap) {
            $named = collect($gap->related ?? [])->pluck('stable_key')->unique();

            foreach ($named as $stableKey) {
                if (! isset($allowed[(string) $stableKey])) {
                    continue;
                }

                $counts[(string) $stableKey] = ($counts[(string) $stableKey] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
