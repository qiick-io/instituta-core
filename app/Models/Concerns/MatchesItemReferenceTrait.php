<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Brain\Data\PerimeterData;
use App\Brain\Support\IndexStringService;
use App\Models\ItemAlias;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Reference resolution shared by live items and immutable revisions. */
trait MatchesItemReferenceTrait
{
    /**
     * An authorized exact UUID wins without sorting every path that could name it.
     * Keep the normal lookup as a fallback for documents named after a UUID.
     *
     * @param  Builder<static>  $query
     */
    public static function firstMatchingReference(Builder $query, string $reference, PerimeterData $perimeter): ?static
    {
        return (Str::isUuid($reference) ? (clone $query)->find($reference) : null)
            ?? $query->matchingReference($reference, $perimeter)->first();
    }

    /**
     * The items a reference names (an id, a stable key or a path), best match first, so `first()`
     * is the item the reference means (#328).
     *
     * Several items in one perimeter can share a stable key or path: the organisation's rule and the
     * client or product overrides of it (`rules/coding`). The exact id wins; then the item of the
     * widest scope (organisation, then company, then product), so an organisation key reads the
     * organisation's own rule and a company key the company's own rule, never one product's
     * override. The path and id make the order total, so the same call always reads the same item.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeMatchingReference(Builder $query, string $reference, ?PerimeterData $perimeter = null, string $identityColumn = 'id', ?int $maximumSequence = null): Builder
    {
        if (preg_match('~^instituta://items/([^/]+)/([^/]+)$~D', $reference, $parts) === 1 && Str::isUuid($parts[1])) {
            $key = rawurldecode($parts[2]);

            return $query->where('source_id', $parts[1])->whereIn('stable_key', [$key, IndexStringService::fit($key)]);
        }

        $storedKey = IndexStringService::fit($reference);
        $storedPath = IndexStringService::fitPath($reference);
        // PostgreSQL (and MySQL uuid columns) reject non-UUID binds on id; only compare id when the
        // reference is a UUID, otherwise match stable_key / path alone.
        $isUuid = Str::isUuid($reference);
        $qualifiedIdentity = $query->qualifyColumn($identityColumn);
        // Alias paths are not UUIDs. Skipping them on id lookups avoids nesting a second and third
        // full perimeter evaluation inside the item query (SQLite parser stack overflow with the
        // credential-aware grant SQL from laravel-access #141).
        $aliases = ($perimeter === null || $isUuid) ? null : ItemAlias::query()->withinPerimeter($perimeter)
            ->join('vault_versions as alias_vault', 'alias_vault.id', '=', 'item_aliases.vault_version_id')
            ->whereColumn('item_aliases.item_id', $qualifiedIdentity)->whereIn('path', [$reference, $storedPath])
            ->when($maximumSequence !== null, fn (Builder $historical) => $historical->where('alias_vault.sequence', '<=', $maximumSequence));

        $query
            ->where(function (Builder $builder) use ($reference, $storedKey, $storedPath, $isUuid, $qualifiedIdentity, $aliases): void {
                $builder->whereIn($builder->qualifyColumn('stable_key'), [$reference, $storedKey])
                    ->orWhereIn($builder->qualifyColumn('path'), [$reference, $storedPath]);

                if ($aliases !== null) {
                    $builder->orWhereExists((clone $aliases)->selectRaw('1'));
                }

                if ($isUuid) {
                    $builder->orWhere($qualifiedIdentity, $reference);
                }
            })
            ->when(
                $isUuid,
                fn (Builder $ordered): Builder => $ordered->orderByRaw(
                    $identityColumn === 'id' ? 'CASE WHEN id = ? THEN 0 ELSE 1 END' : 'CASE WHEN item_id = ? THEN 0 ELSE 1 END',
                    [$reference],
                ),
            )
            ->orderByRaw('CASE WHEN path IN (?, ?) OR stable_key IN (?, ?) THEN 0 ELSE 1 END', [$reference, $storedPath, $reference, $storedKey]);

        if ($aliases !== null) {
            $query->orderByDesc($aliases->select('alias_vault.sequence')->whereColumn('item_aliases.path', '!=', $query->qualifyColumn('path'))
                ->whereColumn('item_aliases.path', '!=', $query->qualifyColumn('stable_key'))->orderByRaw('alias_vault.sequence IS NULL DESC')->orderByDesc('alias_vault.sequence')->orderByDesc('item_aliases.id')->limit(1));
        }

        return $query->widestScopeFirst($identityColumn);
    }

    /**
     * Orders items from the widest scope to the narrowest (organisation, company, product), then by
     * path and id, so a lookup by a key several scopes share is deterministic (#328).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWidestScopeFirst(Builder $query, string $identityColumn = 'id'): Builder
    {
        return $query
            ->orderByRaw('CASE WHEN product_id IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN company_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy($query->qualifyColumn('path'))
            ->orderBy($query->qualifyColumn($identityColumn));
    }
}
