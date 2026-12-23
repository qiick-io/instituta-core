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

    private const int FIRST_USE_PAGE = 2000;

    /** A shorter history cannot tell an unused item from a quiet month. */
    public const int UNUSED_AFTER_DAYS = 90;

    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    /**
     * Counts are keyed by the position of the day in `days`. `first_measured` is the first position
     * with data: earlier days are missing, never zero.
     *
     * @param  array<string, \stdClass>  $items  From visibleItems().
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
    public function activity(PerimeterData $perimeter, array $items, StatsPeriodData $period, ?string $productId, BrainActivityMeasureEnum $measure): array
    {
        $measuredSince = $this->measuredSince($perimeter, $measure, $items);
        $days = $period->days();
        $positions = array_flip($days);
        $column = $measure->column();

        /** @var array<string, array<int, int>> $counts */
        $counts = [];
        // In the order of the index, or MySQL sorts every row of the period into a temporary table on disk.
        foreach ($this->hits($perimeter, $column, $period->from, $period->to)->groupBy('day', 'item_id')
            ->selectRaw("item_id, day, sum({$column}) as hits")->cursor() as $row) {
            $counts[$row->item_id][$positions[$row->day]] = (int) $row->hits;
        }

        $visible = array_filter(
            array_intersect_key($items, $counts), static fn (\stdClass $item): bool => $productId === null || $item->product_id === $productId,
        );
        $totals = array_map(array_sum(...), array_intersect_key($counts, $visible));
        arsort($totals);
        $shown = array_slice($totals, 0, self::ITEM_LIMIT, preserve_keys: true);
        $previous = $period->isComparable($measuredSince)
            ? DB::table('brain_item_days')->whereIn('item_id', array_keys($shown))->whereBetween('day', [$period->previousFrom, $period->previousTo])
                ->groupBy('item_id')->selectRaw("item_id, sum({$column}) as hits")->pluck('hits', 'item_id')
            : null;
        $sections = $this->sections(array_keys($shown), $column, $period, $positions);

        $itemsByArea = [];
        $topSections = [];
        foreach ($shown as $itemId => $total) {
            $item = $visible[$itemId];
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
                'items' => $itemsByArea[$area] ?? [],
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
     * @param  array<string, \stdClass>  $items  From visibleItems().
     * @return array{measured_since: string|null, total: int, items: list<array{id: string, title: string, area: string}>|null}
     */
    public function unused(PerimeterData $perimeter, array $items, ?string $productId): array
    {
        $measuredSince = $this->measuredSince($perimeter, BrainActivityMeasureEnum::Served, $items);
        $start = CarbonImmutable::now('UTC')->startOfDay()->subDays(self::UNUSED_AFTER_DAYS);
        if ($measuredSince === null || $measuredSince > $start->toDateString()) {
            return ['measured_since' => $measuredSince, 'total' => 0, 'items' => null];
        }

        $used = $this->organisationDays($perimeter)->where('day', '>=', $start->toDateString())->distinct()->pluck('item_id')->flip()->all();
        $unused = array_filter(array_diff_key($items, $used), static fn (\stdClass $item): bool => $item->status === ItemStatusEnum::Active->value
            && $start->gt($item->created_at) && ($productId === null || $item->product_id === $productId));
        usort($unused, static fn (\stdClass $left, \stdClass $right): int => [mb_strtolower($left->title), $left->id] <=> [mb_strtolower($right->title), $right->id]);

        return [
            'measured_since' => $measuredSince,
            'total' => count($unused),
            'items' => array_map(
                static fn (\stdClass $item): array => ['id' => $item->id, 'title' => $item->title, 'area' => $item->area], array_slice($unused, 0, self::UNUSED_LIMIT),
            ),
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

    /**
     * Every item the viewer can open. One pass over the perimeter, like the Overview: proving a few
     * thousand used items by ID took ten times longer on MySQL. The result is only good for one request.
     *
     * @return array<string, \stdClass> With id, title, area, product_id, status and created_at.
     */
    public function visibleItems(PerimeterData $perimeter): array
    {
        return Item::query()->withinPerimeter($perimeter)->toBase()
            ->get(['id', 'title', 'area', 'product_id', 'status', 'created_at'])->keyBy('id')->all();
    }

    /**
     * The first day an item the viewer can open was used, so a hidden item never moves the date. A
     * product filter does not move it either: recording started for every product at once.
     *
     * @param  array<string, \stdClass>  $visible
     */
    private function measuredSince(PerimeterData $perimeter, BrainActivityMeasureEnum $measure, array $visible): ?string
    {
        $last = null;
        do {
            // Oldest first, so the first page nearly always holds the answer.
            $page = $this->organisationDays($perimeter)->whereRaw("{$measure->recordedWith()} > 0")
                ->when($last, static fn (Builder $rest, \stdClass $row) => $rest->where('day', '>=', $row->day)
                    ->where(static fn (Builder $after) => $after->where('day', '>', $row->day)->orWhere('item_id', '>', $row->item_id)))
                ->orderBy('day')->orderBy('item_id')->limit(self::FIRST_USE_PAGE)->get(['day', 'item_id']);
            $first = $page->first(static fn (\stdClass $row): bool => isset($visible[$row->item_id]));
            $last = $page->last();
        } while ($first === null && $page->count() === self::FIRST_USE_PAGE);

        return $first?->day;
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
