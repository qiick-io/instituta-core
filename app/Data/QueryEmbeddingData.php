<?php

declare(strict_types=1);

namespace App\Data;

/** Carries a query vector and its exact model into the consistent search read. */
final readonly class QueryEmbeddingData
{
    /** @param  list<float>  $vector */
    public function __construct(
        public string $modelId,
        public array $vector,
        public bool $usesPgVector = false,
    ) {}
}
