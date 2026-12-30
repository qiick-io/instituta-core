<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Enums\VisibilityEnum;
use App\Brain\Support\IndexStringService;
use App\Enums\BrainResultKindEnum;

/**
 * What a context, search or read call returned, as identifiers and labels. Never add text or a person here.
 */
final readonly class BrainCallUsageData
{
    public const string WHOLE_ITEM = '';

    /** A resolved one-liner is tracked separately from a rule statement and section text. */
    public const string RESOLVED_SUMMARY = 'resolved';

    /**
     * @param  array<string, list<string>>|null  $sections  Section keys by item ID. Null when a read found nothing.
     * @param  bool|null  $isLowRelevance  Null when the search mode has no absolute relevance floor.
     * @param  list<string>|null  $omittedItemIds  Distinct authorised items with at least one deferred result.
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
        public ?array $omittedItemIds = null,
    ) {}

    /**
     * An anchor is made from its heading, which can name a person, so only a keyed hash is stored.
     * Row IDs of `item_sections` do not work here: snapshots have none and native edits replace them.
     * A new application key starts new section histories, even with the old one in APP_PREVIOUS_KEYS.
     * A view by section must show the days before its first current key as missing, never as zero.
     */
    public static function sectionKey(string $itemId, string $anchor): string
    {
        return substr(hash_hmac('sha256', $itemId.'#'.IndexStringService::fit($anchor), (string) config('app.key')), 0, 32);
    }

    /**
     * @param  iterable<array{0: string, 1: string|null}>  $pairs  Item ID and anchor, or null for the whole item.
     * @return array<string, list<string>>
     */
    public static function sectionKeys(iterable $pairs): array
    {
        $sections = [];
        foreach ($pairs as [$itemId, $anchor]) {
            $key = $anchor === null ? self::WHOLE_ITEM : self::sectionKey($itemId, $anchor);
            if (! in_array($key, $sections[$itemId] ?? [], true)) {
                $sections[$itemId][] = $key;
            }
        }

        return $sections;
    }

    public function forTask(?string $activityType, ?string $sessionId, bool $isTaskStart): self
    {
        return new self(
            $this->sections, $this->topVisibility, $this->targetProductId, $this->resultKind, $this->isLowRelevance,
            $activityType, $sessionId, $isTaskStart, $this->omittedItemIds,
        );
    }
}
