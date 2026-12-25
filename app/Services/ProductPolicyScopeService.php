<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/** Narrows indexed policy applicability after the caller has applied its read perimeter. */
final class ProductPolicyScopeService
{
    /**
     * The rules area predates the rule type. A legacy note there needs a severity to be a policy.
     *
     * @param  Builder<covariant Item|ItemRevision>  $items
     */
    public static function policies(Builder $items): void
    {
        $items->where(fn (Builder $policies) => $policies->whereIn('type', ['rule', 'decision'])
            ->orWhere(fn (Builder $legacy) => $legacy->where('type', 'note')->where('area', 'rules')->whereNotNull('severity')));
    }

    /**
     * Both frontmatter and product applicability can narrow the indexed scope. Vault revisions
     * store the original JSON attributes as strings inside their metadata.
     *
     * @param  Builder<covariant Item|ItemRevision>  $items
     */
    public static function matchProduct(Builder $items, Product $product): void
    {
        $productKeys = ['fleet', $product->slug, $product->id];
        $isRevision = $items->getModel() instanceof ItemRevision;
        $driver = $items->getModel()->getConnection()->getDriverName();

        if ($isRevision) {
            $declaredProduct = match ($driver) {
                'pgsql' => "(item_revisions.metadata->'item'->>'frontmatter')::json->>'product'",
                'mysql', 'mariadb' => "JSON_UNQUOTE(JSON_EXTRACT(JSON_UNQUOTE(JSON_EXTRACT(item_revisions.metadata, '$.item.frontmatter')), '$.product'))",
                default => "json_extract(json_extract(item_revisions.metadata, '$.item.frontmatter'), '$.product')",
            };
            $items->whereRaw("COALESCE(NULLIF($declaredProduct, ''), 'fleet') IN (?, ?, ?)", $productKeys);
        } else {
            $items->where(fn (Builder $scoped) => $scoped->whereNull('frontmatter->product')
                ->orWhereIn('frontmatter->product', [...$productKeys, '']));
        }

        $products = match ($driver) {
            'pgsql' => ($isRevision ? "(item_revisions.metadata->'item'->>'applies_to')::jsonb" : 'applies_to::jsonb')."->'products'",
            'mysql', 'mariadb' => 'JSON_EXTRACT('.($isRevision ? "JSON_UNQUOTE(JSON_EXTRACT(item_revisions.metadata, '$.item.applies_to'))" : 'applies_to').", '$.products')",
            default => 'json_extract('.($isRevision ? "json_extract(item_revisions.metadata, '$.item.applies_to')" : 'applies_to').", '$.products')",
        };
        $predicate = match ($driver) {
            'pgsql' => "$products IS NULL OR $products = '[]'::jsonb OR ($products) @> jsonb_build_array(CAST(? AS text))",
            'mysql', 'mariadb' => "$products IS NULL OR JSON_LENGTH($products) = 0 OR JSON_CONTAINS($products, JSON_QUOTE(?))",
            default => "$products IS NULL OR json_array_length($products) = 0 OR EXISTS (SELECT 1 FROM json_each($products) WHERE value = ?)",
        };

        $items->whereRaw("($predicate)", [$product->id]);
    }
}
