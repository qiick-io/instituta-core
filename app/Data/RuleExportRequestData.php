<?php

declare(strict_types=1);

namespace App\Data;

/** Selection and publication format for one read of the approved rules. */
final readonly class RuleExportRequestData
{
    public const array DESTINATIONS = ['public', 'private', 'unknown'];

    public const array TARGETS = ['agents_md', 'cursor', 'plain'];

    public const int DEFAULT_BUDGET = 4000;

    public const int MAX_BUDGET = 6000;

    /** @param list<string> $areas Empty means every readable area. */
    public function __construct(
        public ?string $productId,
        public string $destination,
        public string $target,
        public array $areas,
        public int $budget,
        public ?string $currentDigest,
    ) {}

    /** Unknown destinations have the same disclosure boundary and output as public ones. */
    public function isPublic(): bool
    {
        return $this->destination !== 'private';
    }
}
