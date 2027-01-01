<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Data\BrainCallUsageData;
use App\Data\StatsPeriodData;
use App\Enums\BrainActivityMeasureEnum;
use App\Models\Item;
use App\Models\ItemSection;
use App\Services\PerimeterScopeColumnsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which items and sections are used, from the daily totals. Every number is filtered by the live
 * perimeter before it is added up, so a hidden item changes no total, no scale and no count.
 */
final readonly class BrainActivityMetricsService
{
    /** Rows a reader can take in, and the bound of the payload. */
    private const int ITEM_LIMIT = 200;

    private const int SECTIONS_PER_ITEM = 5;

    private const int LIST_LIMIT = 10;

    private const int UNUSED_LIMIT = 50;

    private const int SECTION_BATCH_SIZE = 200;

    /** A shorter history cannot tell an unused item from a quiet month. */
    public const int UNUSED_AFTER_DAYS = 90;

    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    /**
     * Counts are keyed by the position of the day in `days`. `first_measured` is the first position
     * with data: earlier days are missing, never zero.
     *
     * @return array{
     *     measured_since: string|null,
     *     days: list<string>,
     *     first_measured: int,
     *     items_total: int,
     *     items_shown: int,
     *     areas_total: int,
     *     areas: list<array{area: string, total: int, counts: object, items: list<array{id: string, title: string, total: int, previous: int|null, counts: object, sections: list<array{heading: string, total: int, counts: object}>}>}>,
     *     top_sections: list<array{item_id: string, item: string, heading: string, area: string, total: int, last_used_on: string}>
     * }
     */
    public function activity(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId, BrainActivityMeasureEnum $measure): array
    {
        $measuredSince = $this->measuredSince($perimeter, $measure);
        $days = $period->days();
        $positions = array_flip($days);
        $column = $measure->column();

        $visible = $this->visibleItems($perimeter, $productId);
        $hits = $this->hits($perimeter, $column, $period->from, $period->to)
            ->joinSub($visible, 'visible_items', 'visible_items.id', '=', 'brain_item_days.item_id');
        $ranked = (clone $hits)->groupBy('item_id', 'visible_items.title', 'visible_items.area')
            ->selectRaw("item_id, visible_items.title, visible_items.area, sum({$column}) as total");
        $totalItems = DB::query()->fromSub(clone $ranked, 'used_items')->count();
        $shown = $ranked->orderByDesc('total')->orderBy('item_id')->limit(self::ITEM_LIMIT)->get()->keyBy('item_id');

        $counts = [];
        foreach ((clone $hits)->whereIn('item_id', $shown->keys()->all())->groupBy('day', 'item_id')
            ->selectRaw("item_id, day, sum({$column}) as hits")->get() as $row) {
            $counts[$row->item_id][$positions[$row->day]] = (int) $row->hits;
        }

        $previous = $period->isComparable($measuredSince)
            ? DB::table('brain_item_days')->whereIn('item_id', $shown->keys()->all())->whereBetween('day', [$period->previousFrom, $period->previousTo])
                ->groupBy('item_id')->selectRaw("item_id, sum({$column}) as hits")->pluck('hits', 'item_id')
            : null;
        $sections = $this->sections(array_values(array_map(strval(...), $shown->keys()->all())), $column, $period, $positions);

        $itemsByArea = [];
        $topSections = [];
        foreach ($shown as $itemId => $item) {
            $total = (int) $item->total;
            ksort($counts[$itemId]);
            $itemsByArea[$item->area][] = [
                'id' => $itemId, 'title' => $item->title, 'total' => $total,
                'previous' => $previous === null ? null : (int) ($previous[$itemId] ?? 0),
                'counts' => (object) $counts[$itemId],
                'sections' => array_map(static fn (array $section): array => [
                    'heading' => $section['heading'], 'total' => $section['total'], 'counts' => (object) $section['counts'],
                ], array_slice($sections[$itemId] ?? [], 0, self::SECTIONS_PER_ITEM)),
            ];
            foreach ($sections[$itemId] ?? [] as $section) {
                $topSections[] = [
                    'item_id' => $itemId, 'item' => $item->title, 'heading' => $section['heading'], 'area' => $item->area,
                    'total' => $section['total'], 'last_used_on' => $section['last_used_on'],
                ];
            }
        }

        $areaTotals = (clone $hits)->groupBy('visible_items.area')
            ->selectRaw("visible_items.area, sum({$column}) as total");
        $topAreas = (clone $areaTotals)->orderByDesc('total')->orderBy('visible_items.area')->limit(self::ITEM_LIMIT)->pluck('area')->all();
        $areaKeys = array_values(array_unique([...$topAreas, ...array_keys($itemsByArea)]));
        $areaCounts = [];
        foreach ((clone $hits)->whereIn('visible_items.area', $areaKeys)->groupBy('visible_items.area', 'day')
            ->selectRaw("visible_items.area, day, sum({$column}) as hits")->get() as $row) {
            $areaCounts[$row->area][$positions[$row->day]] = (int) $row->hits;
        }

        $areas = [];
        foreach ($areaCounts as $area => $countsByDay) {
            ksort($countsByDay);
            $areas[] = [
                'area' => (string) $area, 'total' => array_sum($countsByDay),
                'counts' => (object) $countsByDay,
                'items' => $itemsByArea[$area] ?? [],
            ];
        }
        usort($areas, static fn (array $left, array $right): int => [$right['total'], $left['area']] <=> [$left['total'], $right['area']]);
        usort($topSections, static fn (array $left, array $right): int => $right['total'] <=> $left['total']);

        return [
            'measured_since' => $measuredSince,
            'days' => $days,
            'first_measured' => $measuredSince === null ? count($days) : count(array_filter($days, static fn (string $day): bool => $day < $measuredSince)),
            'items_total' => $totalItems,
            'items_shown' => $shown->count(),
            'areas_total' => DB::query()->fromSub($areaTotals, 'used_areas')->count(),
            'areas' => $areas,
            'top_sections' => array_slice($topSections, 0, self::LIST_LIMIT),
        ];
    }

    /**
     * Active items that existed for the whole window without a single hit. Null until the window has
     * been measured in full.
     *
     * @return array{measured_since: string|null, total: int, items: list<array{id: string, title: string, area: string}>|null}
     */
    public function unused(PerimeterData $perimeter, ?string $productId): array
    {
        $measuredSince = $this->measuredSince($perimeter, BrainActivityMeasureEnum::Served);
        $start = CarbonImmutable::now('UTC')->startOfDay()->subDays(self::UNUSED_AFTER_DAYS);
        if ($measuredSince === null || $measuredSince > $start->toDateString()) {
            return ['measured_since' => $measuredSince, 'total' => 0, 'items' => null];
        }

        $used = $this->organisationDays($perimeter)->where('day', '>=', $start->toDateString())->select('item_id');
        $unused = $this->visibleItems($perimeter, $productId)->where('items.status', ItemStatusEnum::Active->value)
            ->where('items.created_at', '<', $start)->whereNotIn('items.id', $used);

        return [
            'measured_since' => $measuredSince,
            'total' => (clone $unused)->count(),
            'items' => array_values($unused->orderByRaw('lower(items.title)')->orderBy('items.id')->limit(self::UNUSED_LIMIT)->get()
                ->map(static fn (\stdClass $item): array => ['id' => (string) $item->id, 'title' => (string) $item->title, 'area' => (string) $item->area])->all()),
        ];
    }

    /**
     * Lesson deliveries of the period by item. The caller authorises the items.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int>
     */
    public function deliveries(PerimeterData $perimeter, StatsPeriodData $period, array $itemIds): array
    {
        $column = BrainActivityMeasureEnum::Lessons->column();

        return $this->hits($perimeter, $column, $period->from, $period->to)->whereIn('item_id', $itemIds)->groupBy('item_id')
            ->selectRaw("item_id, sum({$column}) as hits")->pluck('hits', 'item_id')->map(static fn (mixed $hits): int => (int) $hits)->all();
    }

    /** The same item scope is used in each metric without materializing the item IDs. */
    private function visibleItems(PerimeterData $perimeter, ?string $productId = null): Builder
    {
        return Item::query()->withinPerimeter($perimeter)
            ->when($productId !== null, static fn ($query) => $query->where('items.product_id', $productId))
            ->select('items.id', 'items.title', 'items.area')->toBase();
    }

    /** Hidden items and a product filter cannot move the first measured day. */
    private function measuredSince(PerimeterData $perimeter, BrainActivityMeasureEnum $measure): ?string
    {
        return $this->organisationDays($perimeter)->whereRaw("{$measure->recordedWith()} > 0")
            ->whereIn('item_id', $this->visibleItems($perimeter)->select('items.id'))->min('day');
    }

    private function organisationDays(PerimeterData $perimeter): Builder
    {
        return DB::table('brain_item_days')->where('organisation_id', $this->scopeColumns->columnsFor($perimeter)[0]);
    }

    /** @param literal-string $column */
    private function hits(PerimeterData $perimeter, string $column, string $from, string $to): Builder
    {
        return $this->organisationDays($perimeter)
            ->whereBetween('day', [$from, $to])->whereRaw("{$column} > 0");
    }

    /**
     * Sections by item, most used first. The totals hold keyed hashes, so the current anchors are
     * hashed to find their headings. A renamed section starts again under its new heading.
     *
     * @param  list<string>  $itemIds
     * @param  literal-string  $column
     * @param  array<string, int>  $positions
     * @return array<string, list<array{heading: string, total: int, last_used_on: string, counts: array<int, int>}>>
     */
    private function sections(array $itemIds, string $column, StatsPeriodData $period, array $positions): array
    {
        $sections = [];
        $limit = max(self::LIST_LIMIT, self::SECTIONS_PER_ITEM);
        // Current headings can be matched only by recomputing the keyed hash of each anchor.
        ItemSection::query()->whereIn('item_id', $itemIds)->select('id', 'item_id', 'anchor', 'heading')
            ->chunkById(self::SECTION_BATCH_SIZE, function ($batch) use ($column, $period, $positions, $limit, &$sections): void {
                $keys = $batch->keyBy(static fn (ItemSection $section): string => BrainCallUsageData::sectionKey($section->item_id, $section->anchor));
                $counts = [];
                $lastUsed = [];
                $rows = DB::table('brain_item_days')->whereIn('section_key', $keys->keys()->all())
                    ->whereIn('item_id', $batch->pluck('item_id')->unique()->all())->whereBetween('day', [$period->from, $period->to])
                    ->whereRaw("{$column} > 0")->selectRaw("section_key, day, {$column} as hits")->get();
                foreach ($rows as $row) {
                    $counts[$row->section_key][$positions[$row->day]] = (int) $row->hits;
                    $lastUsed[$row->section_key] = max($row->day, $lastUsed[$row->section_key] ?? '');
                }

                foreach ($counts as $key => $hits) {
                    $section = $keys->get($key);
                    if ($section === null) {
                        continue;
                    }

                    ksort($hits);
                    $sections[$section->item_id][] = [
                        'heading' => $section->heading, 'total' => array_sum($hits), 'last_used_on' => $lastUsed[$key], 'counts' => $hits,
                    ];
                }

                foreach ($sections as &$ofItem) {
                    usort($ofItem, static fn (array $left, array $right): int => $right['total'] <=> $left['total']);
                    $ofItem = array_slice($ofItem, 0, $limit);
                }
            });

        return $sections;
    }
}
