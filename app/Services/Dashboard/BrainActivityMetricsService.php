<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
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

        /** @var array<string, array<int, int>> $counts */
        $counts = [];
        foreach ($this->hits($perimeter, $column, $period->from, $period->to)->groupBy('item_id', 'day')
            ->selectRaw("item_id, day, sum({$column}) as hits")->cursor() as $row) {
            $counts[$row->item_id][$positions[$row->day]] = (int) $row->hits;
        }

        $visible = $this->visibleItems($perimeter, array_keys($counts), $productId);
        $totals = array_map(array_sum(...), array_intersect_key($counts, $visible));
        arsort($totals);
        $shown = array_slice($totals, 0, self::ITEM_LIMIT, preserve_keys: true);
        $previous = $period->isComparable($measuredSince)
            ? DB::table('brain_item_days')->whereIn('item_id', array_keys($shown))->whereBetween('day', [$period->previousFrom, $period->previousTo])
                ->groupBy('item_id')->selectRaw("item_id, sum({$column}) as hits")->pluck('hits', 'item_id')
            : null;
        $sections = $this->sections(array_keys($shown), $column, $period, $positions);

        $items = [];
        $topSections = [];
        foreach ($shown as $itemId => $total) {
            $item = $visible[$itemId];
            $items[$item->area][] = [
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

        $areas = [];
        foreach (collect($visible)->groupBy('area', preserveKeys: true) as $area => $ofArea) {
            $areaCounts = [];
            foreach (array_intersect_key($counts, $ofArea->all()) as $itemCounts) {
                foreach ($itemCounts as $position => $hits) {
                    $areaCounts[$position] = ($areaCounts[$position] ?? 0) + $hits;
                }
            }
            $areas[] = [
                'area' => (string) $area, 'total' => array_sum($areaCounts),
                'counts' => (object) $areaCounts,
                'items' => $items[$area] ?? [],
            ];
        }
        usort($areas, static fn (array $left, array $right): int => [$right['total'], $left['area']] <=> [$left['total'], $right['area']]);
        usort($topSections, static fn (array $left, array $right): int => $right['total'] <=> $left['total']);

        return [
            'measured_since' => $measuredSince,
            'days' => $days,
            'first_measured' => $measuredSince === null ? count($days) : count(array_filter($days, static fn (string $day): bool => $day < $measuredSince)),
            'items_total' => count($totals),
            'items_shown' => count($shown),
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

        $items = Item::query()->withinPerimeter($perimeter)
            ->where('status', 'active')->where('created_at', '<', $start)
            ->when($productId !== null, static fn ($query) => $query->where('product_id', $productId))
            ->whereNotExists(static fn (Builder $used) => $used->selectRaw('1')->from('brain_item_days')
                ->whereColumn('brain_item_days.item_id', 'items.id')->where('day', '>=', $start->toDateString()));

        // One pass authorises the items for the list and its total.
        $page = $items->orderBy('title')->orderBy('id')->limit(self::UNUSED_LIMIT)->toBase()
            ->selectRaw('id, title, area, count(*) over () as total')->get();

        return [
            'measured_since' => $measuredSince,
            'total' => (int) ($page->first()->total ?? 0),
            'items' => array_values($page->map(static fn (\stdClass $item): array => ['id' => $item->id, 'title' => $item->title, 'area' => $item->area])->all()),
        ];
    }

    /**
     * Lesson deliveries of the period by item. The caller authorises the items.
     *
     * @return array<string, int>
     */
    public function deliveries(PerimeterData $perimeter, StatsPeriodData $period): array
    {
        $column = BrainActivityMeasureEnum::Lessons->column();

        return $this->hits($perimeter, $column, $period->from, $period->to)->groupBy('item_id')
            ->selectRaw("item_id, sum({$column}) as hits")->pluck('hits', 'item_id')->map(static fn (mixed $hits): int => (int) $hits)->all();
    }

    /**
     * One pass over the perimeter, like the Overview. Proving a few thousand used items by ID took
     * ten times longer on MySQL.
     *
     * @param  list<string>  $itemIds
     * @return array<string, \stdClass> With id, title and area.
     */
    public function visibleItems(PerimeterData $perimeter, array $itemIds, ?string $productId): array
    {
        if ($itemIds === []) {
            return [];
        }

        $wanted = array_flip($itemIds);
        $visible = [];
        $items = Item::query()->withinPerimeter($perimeter)
            ->when($productId !== null, static fn ($query) => $query->where('product_id', $productId))
            ->toBase()->select(['id', 'title', 'area'])->cursor();
        foreach ($items as $item) {
            if (isset($wanted[$item->id])) {
                $visible[$item->id] = $item;
            }
        }

        return $visible;
    }

    private function measuredSince(PerimeterData $perimeter, BrainActivityMeasureEnum $measure): ?string
    {
        return DB::table('brain_item_days')->where('organisation_id', $this->scopeColumns->columnsFor($perimeter)[0])
            ->whereRaw("{$measure->recordedWith()} > 0")->orderBy('day')->value('day');
    }

    /** @param literal-string $column */
    private function hits(PerimeterData $perimeter, string $column, string $from, string $to): Builder
    {
        return DB::table('brain_item_days')->where('organisation_id', $this->scopeColumns->columnsFor($perimeter)[0])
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
        $counts = [];
        $lastUsed = [];
        $rows = DB::table('brain_item_days')->whereIn('item_id', $itemIds)->whereBetween('day', [$period->from, $period->to])
            ->where('section_key', '<>', BrainCallUsageData::WHOLE_ITEM)->whereRaw("{$column} > 0")
            ->selectRaw("item_id, section_key, day, {$column} as hits");
        foreach ($rows->cursor() as $row) {
            $counts[$row->item_id][$row->section_key][$positions[$row->day]] = (int) $row->hits;
            $lastUsed[$row->item_id][$row->section_key] = max($row->day, $lastUsed[$row->item_id][$row->section_key] ?? '');
        }

        $sections = [];
        foreach (ItemSection::query()->toBase()->whereIn('item_id', array_keys($counts))->get(['item_id', 'anchor', 'heading']) as $section) {
            $key = BrainCallUsageData::sectionKey($section->item_id, $section->anchor);
            if (isset($counts[$section->item_id][$key])) {
                $hits = $counts[$section->item_id][$key];
                $sections[$section->item_id][] = [
                    'heading' => $section->heading, 'total' => array_sum($hits), 'last_used_on' => $lastUsed[$section->item_id][$key], 'counts' => $hits,
                ];
            }
        }
        foreach ($sections as &$ofItem) {
            usort($ofItem, static fn (array $left, array $right): int => $right['total'] <=> $left['total']);
        }

        return $sections;
    }
}
