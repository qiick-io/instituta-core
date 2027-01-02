<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\BrainArea;
use Illuminate\Support\Facades\Lang;

/** Reads the names an organisation gave its areas (#796). */
final readonly class BrainAreaService
{
    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    /**
     * Names by area key. Pass the areas a reader already sees: the name of any other area stays hidden.
     *
     * @param  list<string>  $areas
     * @return array<string, string>
     */
    public function names(PerimeterData $perimeter, array $areas): array
    {
        $organisationId = $this->scopeColumns->columnsFor($perimeter)[0];

        if ($organisationId === null || $areas === []) {
            return [];
        }

        return array_intersect_key(
            BrainArea::query()->where('organisation_id', $organisationId)->whereIn('key', $areas)->orderBy('key')->pluck('name', 'key')->all(),
            array_flip($areas),
        );
    }

    /**
     * Every stored name. Only for an owner of the whole organisation.
     *
     * @return array<string, string>
     */
    public function all(string $organisationId): array
    {
        /** @var array<string, string> */
        return BrainArea::query()->where('organisation_id', $organisationId)->orderBy('key')->pluck('name', 'key')->all();
    }

    /** What a server-searched picker shows: the name an owner gave, then the translated built-in area, then the key. */
    public function label(string $area, ?string $name): string
    {
        return $name ?? (Lang::has('areas.'.$area) ? (string) __('areas.'.$area) : $area);
    }

    /** Whether this reader sees areas that have a name and no visible content. */
    public function canSeeAll(PerimeterData $perimeter): bool
    {
        return $perimeter->scopeType === ScopeTypeEnum::Organisation && $perimeter->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }
}
