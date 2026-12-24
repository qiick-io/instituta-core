<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\Product;
use App\Services\Authorization\BrainAuthorizationMemoService;
use Illuminate\Support\Str;

/**
 * The organisation / company / product columns of a perimeter's scope, for rows that store
 * all three (proposals, audit calls, sources). One place, so every writer agrees.
 */
final class PerimeterScopeColumnsService
{
    /**
     * @return array{0: string|null, 1: string|null, 2: string|null} organisation, company, product ids
     */
    public function columnsFor(PerimeterData $perimeter): array
    {
        return $this->remembered($perimeter->scopeType, $perimeter->scopeId);
    }

    /**
     * The columns of a scope, read once per request until something is written.
     *
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    public function remembered(ScopeTypeEnum $scopeType, string $scopeId): array
    {
        return BrainAuthorizationMemoService::remember(
            ['scope-columns', $scopeType, $scopeId],
            fn (): array => $this->forScope($scopeType, $scopeId),
        );
    }

    /** Whether the product belongs to this scope now. The columns come from the primary, because credentials rely on them. */
    public function coversProduct(ScopeTypeEnum $scopeType, string $scopeId, string $productId): bool
    {
        if (! Str::isUuid($productId) || strtolower($productId) !== $productId) {
            return false;
        }

        if ($scopeType === ScopeTypeEnum::Product) {
            return $scopeId === $productId;
        }
        [$organisationId, $companyId] = $this->remembered(ScopeTypeEnum::Product, $productId);

        return $scopeId === ($scopeType === ScopeTypeEnum::Company ? $companyId : $organisationId);
    }

    /** The same access narrowed to one product inside its scope, or null when the scope does not cover it. */
    public function withinProduct(PerimeterData $perimeter, string $productId): ?PerimeterData
    {
        return $this->coversProduct($perimeter->scopeType, $perimeter->scopeId, $productId)
            ? new PerimeterData(...[...get_object_vars($perimeter), 'scopeType' => ScopeTypeEnum::Product, 'scopeId' => $productId])
            : null;
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null} */
    public function forScope(ScopeTypeEnum $scopeType, string $scopeId): array
    {
        if (! Str::isUuid($scopeId) || strtolower($scopeId) !== $scopeId) {
            return [null, null, null];
        }

        return match ($scopeType) {
            ScopeTypeEnum::Organisation => [$scopeId, null, null],
            ScopeTypeEnum::Company => [
                Company::query()->useWritePdo()->whereKey($scopeId)->value('organisation_id'),
                $scopeId,
                null,
            ],
            ScopeTypeEnum::Product => $this->productColumns($scopeId),
        };
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function productColumns(string $productId): array
    {
        $product = Product::query()->useWritePdo()->leftJoin('companies', 'companies.id', '=', 'products.company_id')
            ->where('products.id', $productId)->toBase()->first(['companies.organisation_id', 'products.company_id']);

        return [$product?->organisation_id, $product?->company_id, $productId];
    }
}
