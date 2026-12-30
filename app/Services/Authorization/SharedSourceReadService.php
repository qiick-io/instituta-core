<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\ResetLegacySourceSharingAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\ItemRevision;
use App\Models\Product;
use App\Models\Source;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProductPolicyScopeService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Resources\PerimeterEvaluatorService;

/** Evaluates shared content as a read in the recipient scope while preserving its original ownership. */
final readonly class SharedSourceReadService
{
    private const array TYPES = ['items', 'item_aliases', 'item_changes', 'item_revisions'];

    public function __construct(
        private PerimeterEvaluatorService $evaluator,
        private PerimeterScopeColumnsService $columns,
    ) {}

    /** @param list<string>|null $recordIds */
    public function itemKeys(PerimeterData $perimeter, PerimeterRequestData $request, string $table, string $candidateTable, ?array $recordIds = null): ?Builder
    {
        if ($request->action !== BrainResourceRegistryService::READ || $perimeter->scopeType === ScopeTypeEnum::Organisation
            || ! in_array($table, self::TYPES, true)) {
            return null;
        }

        [$organisationId, $companyId, $productId] = $this->columns->columnsFor($perimeter);
        $sources = $this->sourcesFor($organisationId, $companyId);
        if (($productId !== null && ! $this->inheritsFromParent($productId)) || ! $sources->exists()) {
            return null;
        }

        // Shadow the typed evaluator candidate with a recipient-only relation for this read.
        // Include only indexed content. Source settings, proposal scopes and write checks keep their original boundary.
        $shared = DB::table($table.' as indexed')
            ->join('companies as recipient', fn (JoinClause $join) => $join
                ->on('recipient.organisation_id', '=', 'indexed.organisation_id')->where('recipient.id', $companyId))
            ->leftJoin('products as recipient_product', fn (JoinClause $join) => $join
                ->on('recipient_product.company_id', '=', 'recipient.id')->where('recipient_product.id', $productId))
            ->where('indexed.organisation_id', $organisationId)
            ->whereIn('indexed.source_id', $sources->select('id'))
            ->select([
                'indexed.id as record_key', 'indexed.organisation_id',
                'recipient.id as company_id', 'recipient_product.id as product_id',
                'indexed.path', 'indexed.area', 'indexed.visibility',
            ]);
        $authorised = $this->evaluator->constraintFor($request, $table)->query()->select('record_key');
        if ($recordIds !== null) {
            $shared->whereIn('indexed.id', $recordIds);
        }
        $productMemberships = "select record_key, organisation_id, product_id from {$candidateTable} where product_id is not null";

        // Use the row UUID directly to keep pinned reads within SQLite's parser depth.
        $sql = "with {$candidateTable} as ({$shared->toSql()}), brain_perimeter_product_scope as ({$productMemberships}) {$authorised->toSql()}";

        return DB::query()->fromSub($sql, 'shared_source_records')
            ->addBinding([...$shared->getBindings(), ...$authorised->getBindings()], 'from')
            ->select('record_key');
    }

    /** @return EloquentBuilder<Source> */
    public function sourcesFor(?string $organisationId, ?string $companyId): EloquentBuilder
    {
        return Source::query()->useWritePdo()->where('organisation_id', $organisationId)->whereNotNull('company_id')
            ->where('company_id', '!=', $companyId)->whereNull('product_id')
            ->where('scope_type', ScopeTypeEnum::Company)->shared()
            ->whereExists(DB::table('settings')->where(ResetLegacySourceSharingAction::marker()));
    }

    private function inheritsFromParent(string $productId): bool
    {
        return Product::query()->useWritePdo()->whereKey($productId)->where('inherits_from_parent', true)->exists();
    }

    /**
     * After perimeter authorization, contract reads keep their product-layer rule
     * and include the company sources explicitly shared with the product's company.
     *
     * @template Record of \App\Models\Item|\App\Models\ItemRevision
     *
     * @param  EloquentBuilder<Record>  $items
     * @return EloquentBuilder<Record>
     */
    public function productLayer(EloquentBuilder $items, PerimeterData $perimeter, bool $shouldIncludeParentPolicies = false): EloquentBuilder
    {
        $this->applyProductLayer($items, $perimeter, $shouldIncludeParentPolicies);

        return $items;
    }

    /**
     * Restrict an already authorised query, reusing the selected product when it is the credential's product.
     *
     * @param  EloquentBuilder<covariant \App\Models\Item|ItemRevision>  $items
     */
    public function applyProductLayer(EloquentBuilder $items, PerimeterData $perimeter, bool $shouldIncludeParentPolicies = false, ?Product $knownProduct = null): void
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            return;
        }

        $product = $knownProduct?->id === $perimeter->scopeId
            ? $knownProduct
            : Product::query()->useWritePdo()->find($perimeter->scopeId);
        if ($product === null || ! $product->inherits_from_parent) {
            $items->where('product_id', $perimeter->scopeId);

            return;
        }

        [$organisationId, $companyId] = $this->columns->columnsFor($perimeter);

        $items->where(function (EloquentBuilder $layer) use ($organisationId, $companyId, $product, $shouldIncludeParentPolicies): void {
            $layer->where('product_id', $product->id)
                ->orWhereIn('source_id', $this->sourcesFor($organisationId, $companyId)->select('id'));

            if (! $shouldIncludeParentPolicies) {
                return;
            }

            $layer->orWhere(function (EloquentBuilder $policies) use ($product, $companyId): void {
                $policies->whereNull('product_id')->where(fn (EloquentBuilder $parents) => $parents
                    ->where('company_id', $companyId)->orWhereNull('company_id'));
                ProductPolicyScopeService::policies($policies);
                ProductPolicyScopeService::matchProduct($policies, $product);
            });
        });
    }
}
