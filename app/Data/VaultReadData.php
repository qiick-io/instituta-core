<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\ContextFreeze;
use App\Models\VaultVersion;

/** Keeps one publication selection for the whole read, including an empty first publication. */
final readonly class VaultReadData
{
    public function __construct(
        public ?VaultVersion $snapshot,
        public bool $isPublishedFallback = false,
        public ?ContextFreeze $freeze = null,
    ) {}

    public function usesLiveIndex(): bool
    {
        return $this->snapshot === null && ! $this->isPublishedFallback;
    }
}
