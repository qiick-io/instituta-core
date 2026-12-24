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
