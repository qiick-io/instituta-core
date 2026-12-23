<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Support\IndexStringService;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemRevision;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Resolves an exact reference on indexed candidates, so a read costs the same in a large brain. */
final readonly class ItemReferenceService
{
    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /**
     * The items a reference names inside the perimeter, best match first. Finds the candidates by
     * index before authorising them, so neither a hit nor a miss evaluates the whole brain.
     *
     * @return Builder<Item>
     */
    public function named(PerimeterData $perimeter, string $reference): Builder
    {
        return $this->perimeters->restrict(Item::query(), $perimeter, recordIds: $this->candidates($perimeter, $reference))
            ->matchingReference($reference, $perimeter);
    }

    /**
     * The IDs of every item the reference can name now or in a snapshot, readable or not. Never
     * return them to a caller. Without a match, an ID that names nothing keeps the same query.
     *
     * @return non-empty-list<string>
     */
    public function candidates(PerimeterData $perimeter, string $reference): array
    {
        $organisationId = $this->scopeColumns->columnsFor($perimeter)[0];
        $sources = Source::query()->select('id')->where('organisation_id', $organisationId);
        $keys = [$reference, IndexStringService::fit($reference)];
        $paths = [$reference, IndexStringService::fitPath($reference)];
        if (preg_match('~^instituta://items/([^/]+)/([^/]+)$~D', $reference, $parts) === 1 && Str::isUuid($parts[1])) {
            $sources->whereKey($parts[1]);
            $keys = [rawurldecode($parts[2]), IndexStringService::fit(rawurldecode($parts[2]))];
            $paths = [];
        }

        // One indexed lookup per column: an OR across both would scan the organisation.
        $ids = Str::isUuid($reference) ? [strtolower($reference)] : [];
        foreach ([[Item::class, 'id'], [ItemRevision::class, 'item_id']] as [$model, $identity]) {
            $ids = [...$ids, ...$model::query()->useWritePdo()->whereIn('source_id', $sources)->whereIn('stable_key', $keys)->distinct()->pluck($identity)->all()];
        }
        foreach ($paths === [] ? [] : [[Item::class, 'id'], [ItemRevision::class, 'item_id'], [ItemAlias::class, 'item_id']] as [$model, $identity]) {
            $ids = [...$ids, ...$model::query()->useWritePdo()->where('organisation_id', $organisationId)->whereIn('path', $paths)->distinct()->pluck($identity)->all()];
        }

        return array_values(array_unique(array_filter($ids, is_string(...)))) ?: [Uuid::NIL];
    }

    /**
     * The former paths the reference matches, readable or not.
     *
     * @return non-empty-list<string>
     */
    public function aliasIds(PerimeterData $perimeter, string $reference): array
    {
        return array_values(ItemAlias::query()->useWritePdo()->where('organisation_id', $this->scopeColumns->columnsFor($perimeter)[0])
            ->whereIn('path', [$reference, IndexStringService::fitPath($reference)])->get(['id'])->map(static fn (ItemAlias $alias): string => $alias->id)->all()) ?: [Uuid::NIL];
    }
}
