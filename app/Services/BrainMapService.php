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

    public function __construct(
        private readonly BrainAreaService $areaNames,
    ) {}

    /**
     * @param  bool  $isForOwner  The reader stands for an owner of the whole organisation, whatever role this perimeter has.
     * @return list<array{area: string, name: string|null, count: int, empty: bool}>
     */
    public function areas(PerimeterData $perimeter, bool $isForOwner = false): array
    {
        return $this->areasFromCounts(
            $perimeter,
            Item::query()
                ->withinPerimeter($perimeter)
                ->select('area', DB::raw('count(*) as aggregate'))
                ->groupBy('area')
                ->pluck('aggregate', 'area'),
            $isForOwner,
        );
    }

    /**
     * Every known area with its count, then the unknown ones that hold items. An owner of the whole
     * organisation also gets the created areas without content.
     *
     * @param  Collection<array-key, mixed>  $counts
     * @return list<array{area: string, name: string|null, count: int, empty: bool}>
     */
    public function areasFromCounts(PerimeterData $perimeter, Collection $counts, bool $isForOwner = false): array
    {
        $isForOwner = $isForOwner || $this->areaNames->canSeeAll($perimeter);
        $names = $isForOwner
            ? $this->areaNames->all($perimeter->scopeId)
            : $this->areaNames->names($perimeter, array_values(array_map(strval(...), $counts->keys()->all())));
        $rows = [];
        foreach (self::AREAS as $area) {
            // Under an area limit (#334) the map shows the allowed areas only, never a gap elsewhere.
            if (! $perimeter->allowsArea($area)) {
                continue;
            }

            $count = (int) ($counts[$area] ?? 0);
            $rows[] = [
                'area' => $area,
                'name' => $names[$area] ?? null,
                'count' => $count,
                'empty' => $count === 0,
            ];
        }

        // Unknown areas still show so nothing is hidden.
        $createdAreas = $isForOwner ? array_fill_keys(array_keys($names), 0) : [];
        foreach ($counts->all() + $createdAreas as $area => $aggregate) {
            if (in_array($area, self::AREAS, true)) {
                continue;
            }
            $rows[] = [
                'area' => (string) $area,
                'name' => $names[$area] ?? null,
                'count' => (int) $aggregate,
                'empty' => (int) $aggregate === 0,
            ];
        }

        return $rows;
    }

    /**
     * The areas an access limit can name in an organisation (#334): the canonical ones, then any
     * other area its items use, alphabetically, then the created ones without content.
     *
     * @param  Builder<Item>  $items
     * @param  string|null  $ownerOrganisationId  The organisation the reader owns as a whole.
     * @return list<string>
     */
    public function areasOf(Builder $items, ?string $ownerOrganisationId = null): array
    {
        /** @var list<string> $usedAreas */
        $usedAreas = $items
            ->distinct()
            ->orderBy('area')
            ->pluck('area')
            ->all();

        return array_values(array_unique([...self::AREAS, ...$usedAreas, ...$this->createdAreas($ownerOrganisationId)]));
    }

    /** @return list<string> */
    public function createdAreas(?string $ownerOrganisationId): array
    {
        // PHP turns a numeric key into an integer.
        return $ownerOrganisationId === null ? [] : array_map(strval(...), array_keys($this->areaNames->all($ownerOrganisationId)));
    }
}
