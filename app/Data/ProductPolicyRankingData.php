<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Item;
use App\Services\SectionRetrievalService;

/** The products a read applies policies for, and the fleet entries they override within its perimeter and snapshot. */
final readonly class ProductPolicyRankingData
{
    /**
     * @param  string|null  $productId  The selected product. The item query already matches its selectors.
     * @param  array<string, string>  $overriddenItems  Winning item IDs keyed by the fleet item they replace.
     * @param  array<string, string>  $namedProducts  Slugs by ID of the products a task names without selecting one.
     * @param  array<string, true>  $conflictingKeys  Resolution keys without a unique source in the selected layer.
     */
    public function __construct(
        public ?string $productId,
        public array $overriddenItems,
        public array $namedProducts = [],
        public array $conflictingKeys = [],
    ) {}

    public function hasConflict(Item $item): bool
    {
        return $this->conflictingKeys !== [] && isset($this->conflictingKeys[$item->resolution_key]);
    }

    /** A named product leaves the item query unscoped, so every product selector of the item must match it. */
    public function productFor(Item $item): ?string
    {
        if ($this->productId !== null) {
            return $this->productId;
        }

        $declared = SectionRetrievalService::declaredProduct($item);
        $products = $item->applies_to['products'] ?? [];

        return array_find_key($this->namedProducts, static fn (string $slug, string $id): bool => in_array($item->product_id, [null, $id], true)
            && in_array($declared, [null, $slug, $id], true)
            && ($products === [] || in_array($id, $products, true)));
    }
}
