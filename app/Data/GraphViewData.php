<?php

declare(strict_types=1);

namespace App\Data;

/**
 * Query-string view of the brain graph: which node or filter the bounded payload starts from.
 */
final readonly class GraphViewData
{
    /**
     * @param  list<string>  $areas
     * @param  list<string>  $review
     */
    public function __construct(
        public ?string $focus,
        public ?string $to,
        public array $areas,
        public array $review,
        public string $search,
    ) {}
}
