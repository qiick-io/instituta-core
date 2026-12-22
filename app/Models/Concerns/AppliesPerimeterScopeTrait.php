<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Brain\Data\PerimeterData;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single query scope that applies PerimeterData to models with scope columns: the scope, the
 * visibility ceiling, and the area and path limits.
 *
 * @method static Builder<static> withinPerimeter(PerimeterData $perimeter, bool $shouldMaterializeKeys = false, bool $shouldUseRecordLookup = false)
 */
trait AppliesPerimeterScopeTrait
{
    /** MySQL views expose the invisible index key in SELECT *, so keep it out of hydrated records. */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $attributes = (array) $attributes;
        unset($attributes['perimeter_record_key']);

        return parent::newFromBuilder($attributes, $connection);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithinPerimeter(
        Builder $query,
        PerimeterData $perimeter,
        bool $shouldMaterializeKeys = false,
        bool $shouldUseRecordLookup = false,
    ): Builder {
        return app(BrainPerimeterQueryService::class)->restrict(
            $query,
            $perimeter,
            shouldMaterializeKeys: $shouldMaterializeKeys,
            shouldUseRecordLookup: $shouldUseRecordLookup,
        );
    }

    /**
     * Rows whose `path` is one of the folders or inside one. Shared with the rows that store a path
     * without the item columns (proposals). The SQL names the column unqualified: no query of the
     * app joins a second table with a `path`.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $pathPrefixes
     */
    public static function wherePathWithin(Builder $query, array $pathPrefixes): void
    {
        $query->where(function (Builder $builder) use ($pathPrefixes): void {
            foreach ($pathPrefixes as $pathPrefix) {
                // A prefix comparison instead of LIKE, where `_` and `%` in a folder name would match anything.
                $builder->orWhere('path', $pathPrefix)
                    ->orWhereRaw('substr(path, 1, ?) = ?', [mb_strlen($pathPrefix) + 1, $pathPrefix.'/']);
            }
        });
    }
}
