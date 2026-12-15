<?php

declare(strict_types=1);

namespace App\Data;

/** The selected product and fleet entries it overrides within this read's perimeter and snapshot. */
final readonly class ProductPolicyRankingData
{
    /** @param  array<string, true>  $overriddenItems */
    public function __construct(public string $productId, public array $overriddenItems) {}
}
