<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Enums\VisibilityEnum;
use App\Enums\BrainResultKindEnum;

/**
 * What a context, search or read call returned, as identifiers and labels. Never add text or a person here.
 */
final readonly class BrainCallUsageData
{
    /**
     * @param  array<string, list<string>>|null  $sections  Anchors by item ID. An empty anchor is the whole item. Null when a read found nothing.
     * @param  bool|null  $isLowRelevance  Null when the search mode has no absolute relevance floor.
     */
    public function __construct(
        public ?array $sections,
        public ?VisibilityEnum $topVisibility = null,
        public ?string $targetProductId = null,
        public ?BrainResultKindEnum $resultKind = null,
        public ?bool $isLowRelevance = null,
        public ?string $activityType = null,
        public ?string $sessionId = null,
        public bool $isTaskStart = false,
    ) {}

    /**
     * @param  iterable<array{0: string, 1: string}>  $pairs  Item ID and anchor.
     * @return array<string, list<string>>
     */
    public static function anchorsByItem(iterable $pairs): array
    {
        $sections = [];
        foreach ($pairs as [$itemId, $anchor]) {
            if (! in_array($anchor, $sections[$itemId] ?? [], true)) {
                $sections[$itemId][] = $anchor;
            }
        }

        return $sections;
    }

    public function forTask(?string $activityType, ?string $sessionId, bool $isTaskStart): self
    {
        return new self(
            $this->sections, $this->topVisibility, $this->targetProductId, $this->resultKind, $this->isLowRelevance,
            $activityType, $sessionId, $isTaskStart,
        );
    }
}
