<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Area coverage map for the human UI (counts inside the session perimeter).
 */
final class BrainMapService
{
    /** MySQL keeps every bound ID in memory while a statement runs, so the brain's size must not set the list's. */
    public const int ITEM_ID_BATCH_SIZE = 1_000;

    /**
     * Canonical areas from docs/FORMAT.md — empty ones still appear as gaps.
     *
     * @var list<string>
     */
    public const AREAS = [
        'rules',
        'decisions',
        'style',
        'glossary',
        'design-system',
        'plans',
        'connected-systems',
        'notes',
    ];

    /**
     * @return list<array{area: string, count: int, empty: bool}>
     */
    public function areas(PerimeterData $perimeter): array
    {
        return $this->areasFromCounts(
            $perimeter,
            Item::query()
                ->withinPerimeter($perimeter)
                ->select('area', DB::raw('count(*) as aggregate'))
                ->groupBy('area')
                ->pluck('aggregate', 'area'),
        );
    }

    /**
     * Area coverage from an already-authorized item-id set (dashboard reuses one ACL pass).
     *
     * @param  iterable<int, string|int>  $itemIds
     * @return list<array{area: string, count: int, empty: bool}>
     */
    public function areasForItemIds(PerimeterData $perimeter, iterable $itemIds): array
    {
        /** @var array<string, int> $counts */
        $counts = [];

        foreach (collect($itemIds)->chunk(self::ITEM_ID_BATCH_SIZE) as $ids) {
            $areas = Item::query()->whereIn('id', $ids)
                ->select('area', DB::raw('count(*) as aggregate'))->groupBy('area')->pluck('aggregate', 'area');

            foreach ($areas as $area => $aggregate) {
                $counts[$area] = ($counts[$area] ?? 0) + (int) $aggregate;
            }
        }

        return $this->areasFromCounts($perimeter, collect($counts));
    }

    /**
     * @param  Collection<string, mixed>  $counts
     * @return list<array{area: string, count: int, empty: bool}>
     */
    private function areasFromCounts(PerimeterData $perimeter, Collection $counts): array
    {
        $rows = [];
        foreach (self::AREAS as $area) {
            // Under an area limit (#334) the map shows the allowed areas only, never a gap elsewhere.
            if (! $perimeter->allowsArea($area)) {
                continue;
            }

            $count = (int) ($counts[$area] ?? 0);
            $rows[] = [
                'area' => $area,
                'count' => $count,
                'empty' => $count === 0,
            ];
        }

        // Unknown areas still show so nothing is hidden.
        foreach ($counts as $area => $aggregate) {
            if (in_array($area, self::AREAS, true)) {
                continue;
            }
            $rows[] = [
                'area' => (string) $area,
                'count' => (int) $aggregate,
                'empty' => false,
            ];
        }

        return $rows;
    }

    /**
     * The areas an access limit can name in an organisation (#334): the canonical ones, then any
     * other area its items use, alphabetically.
     *
     * @param  Builder<Item>  $items
     * @return list<string>
     */
    public function areasOf(Builder $items): array
    {
        /** @var list<string> $usedAreas */
        $usedAreas = $items
            ->distinct()
            ->orderBy('area')
            ->pluck('area')
            ->all();

        return array_values(array_unique([...self::AREAS, ...$usedAreas]));
    }
}
