<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Product;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainPerimeterViewsService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\SharedSourceReadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use SensitiveParameter;

/**
 * Human UI resolved view: product > company > organisation keys with origin.
 */
final class BrainResolvedService
{
    /**
     * @return list<array{id: string, name: string, slug: string}>
     */
    public function products(PerimeterData $perimeter): array
    {
        /** @var list<array{id: string, name: string, slug: string}> $products */
        $products = $this->visibleProducts($perimeter)->orderBy('name')->get(['id', 'name', 'slug'])
            ->map(static fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
            ])
            ->values()
            ->all();

        return $products;
    }

    /**
     * The visible products whose name or slug the task contains as whole words.
     *
     * @return Collection<int, Product>
     */
    public function namedProducts(PerimeterData $perimeter, #[SensitiveParameter] string $task): Collection
    {
        $words = static fn (string $text): string => ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))).' ';
        $taskWords = $words($task);
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);

        // Match the names first. Checking which products are visible expands the whole perimeter.
        $namedIds = Product::query()->useWritePdo()
            ->whereIn('company_id', Company::query()->where('organisation_id', $organisationId)->select('id'))->get(['id', 'name', 'slug'])
            ->filter(static fn (Product $product): bool => str_contains($taskWords, $words($product->slug)) || str_contains($taskWords, $words($product->name)))
            ->modelKeys();

        return $namedIds === [] ? new Collection : $this->visibleProducts($perimeter)->whereKey($namedIds)->get(['id', 'name', 'slug', 'company_id']);
    }

    /** A directly readable product needs no proof from the items it inherits. */
    public function findVisibleProduct(PerimeterData $perimeter, string $productId): ?Product
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product && ! $perimeter->isLimited()) {
            $direct = app(BrainPerimeterQueryService::class)->restrict(Product::query(), $perimeter, recordIds: [$productId]);
            $product = $this->withinScope($direct, $perimeter)->with('company')->first();
            if ($product !== null) {
                return $product;
            }
        }

        return $this->visibleProducts($perimeter)->with('company')->find($productId);
    }

    /** @return Builder<Product> */
    public function visibleProducts(PerimeterData $perimeter): Builder
    {
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            // The credential is bound to this product, also when a folder or area limit hides the product record.
            return Product::query()->useWritePdo()->whereKey($perimeter->scopeId);
        }

        $authorizedProducts = app(BrainPerimeterQueryService::class)->restrict(Product::query(), $perimeter)->select('products.id');
        $itemCandidates = app(BrainResourceRegistryService::class)->candidateTable('items');
        $itemProductScope = app(BrainPerimeterViewsService::class)->productScopeSql($itemCandidates);
        $inheritingProducts = Item::query()->withinPerimeter($perimeter)
            ->join("{$itemCandidates} as item_records", 'item_records.record_id', '=', 'items.id')
            ->joinSub($itemProductScope, 'item_products', fn (JoinClause $join): JoinClause => $join
                ->on('item_products.record_key', '=', 'item_records.record_key')
                ->on('item_products.organisation_id', '=', 'item_records.organisation_id'))
            ->select('item_products.product_id');
        // A limit hides the product records, but readable content that another client shares still reaches
        // every product that inherits. Two sharing clients are enough: each product has one that is not its own.
        $sharingCompanies = $perimeter->isLimited()
            ? Item::query()->withinPerimeter($perimeter)->whereIn('items.source_id', app(SharedSourceReadService::class)
                ->sourcesFor(app(PerimeterScopeColumnsService::class)->columnsFor($perimeter)[0], null)->select('id'))
                ->distinct()->limit(2)->pluck('items.company_id')
            : collect();

        // An authorised inherited item may make its own subtree usable, but cannot select a different client's product.
        $products = Product::query()->useWritePdo()->where(fn (Builder $products) => $products
            ->whereIn('products.id', $authorizedProducts)->orWhereIn('products.id', $inheritingProducts)
            ->when($sharingCompanies->isNotEmpty(), fn (Builder $usable) => $usable->orWhere(fn (Builder $recipients) => $recipients
                ->where('products.inherits_from_parent', true)
                ->when($sharingCompanies->count() === 1, fn (Builder $others) => $others->where('products.company_id', '!=', $sharingCompanies->first())))));

        return $this->withinScope($products, $perimeter);
    }

    /**
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    private function withinScope(Builder $products, PerimeterData $perimeter): Builder
    {
        return $perimeter->scopeType === ScopeTypeEnum::Organisation
            ? $products->whereRelation('company', 'organisation_id', $perimeter->scopeId)
            : $products->where('products.company_id', $perimeter->scopeId);
    }

    /**
     * @return array{product_id: string|null, entries: list<array<string, mixed>>, token_estimate: int, agent_view: list<array<string, mixed>>}
     */
    public function resolve(PerimeterData $perimeter, ?string $productId): array
    {
        $products = $this->products($perimeter);
        $selectedId = $productId === '' || $productId === null ? ($products[0]['id'] ?? null) : $productId;
        $hasProduct = in_array($selectedId, array_column($products, 'id'), true);
        $entries = $hasProduct
            ? app(IndexedContractService::class)->resolveForView($perimeter, $selectedId)
            : [];
        $entries = array_map(static fn (array $entry): array => [
            ...Arr::only($entry, ['id', 'resolution_key', 'title', 'summary', 'visibility', 'token_estimate', 'policy_scope', 'overridden_for_product']),
            'origin' => Arr::only($entry['origin'], ['scope_type', 'scope_id', 'path', 'commit']),
        ], $entries);

        $agentView = array_map(static fn (array $entry): array => [
            'resolution_key' => $entry['resolution_key'],
            'title' => $entry['title'],
            'summary' => $entry['summary'],
            'origin' => $entry['origin']['scope_type'],
            'visibility' => $entry['visibility'],
            'policy_scope' => $entry['policy_scope'],
            'overridden_for_product' => $entry['overridden_for_product'],
        ], $entries);

        return [
            'product_id' => $hasProduct ? $selectedId : null,
            'entries' => $entries,
            'token_estimate' => array_sum(array_column($entries, 'token_estimate')),
            'agent_view' => $agentView,
        ];
    }
}
