<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Scanners\HiddenMarkupScanner;
use App\Brain\Support\MarkdownStructureParser;
use App\Models\Item;
use App\Models\ItemSection;
use Closure;
use DateTimeInterface;

/**
 * Reads retrieval policy from indexed frontmatter without changing source trust or authorization.
 *
 * @phpstan-type SectionPolicy array{status: string, superseded_by: string|null, authority: 'governing'|'evidence'}
 * @phpstan-type SectionMirror array{mirror: string, canonical: string, is_generated: bool}
 */
final class SectionRetrievalService
{
    public const int SHORT_SECTION_MAX_TOKENS = 500;

    /** Leave very large candidate bodies in the database and use their existing text hash. */
    public const int MIRROR_TEXT_LIMIT = 65536;

    /** @return SectionPolicy */
    public static function metadata(Item $item, ItemSection $section, string $trust, DateTimeInterface $effectiveAt, ?string $productId = null): array
    {
        $policy = self::sectionPolicy($item, $trust, $effectiveAt, $productId)($section->anchor);
        if ($policy['authority'] === 'governing' && HiddenMarkupScanner::hasHiddenMarkup($section->markdown ?? $section->body ?? '')) {
            $policy['authority'] = 'evidence';
        }

        return $policy;
    }

    /**
     * Read the item's declarations and eligibility once for all its matching sections.
     *
     * @return Closure(string): SectionPolicy
     */
    public static function sectionPolicy(Item $item, string $trust, DateTimeInterface $effectiveAt, ?string $productId): Closure
    {
        $itemStatus = $item->status;
        $itemDeclaration = $item->frontmatter ?? [];
        // Older indexes may have treated proposed notes as active before the status was recognised.
        if ($itemStatus->isCurrent() && in_array($itemDeclaration['status'] ?? null, ['proposed', 'in_review'], true)) {
            $itemStatus = ItemStatusEnum::Draft;
        }

        $sections = $itemDeclaration['sections'] ?? null;
        $itemSuccessor = $item->superseded_by ?? null;
        $canGovern = $itemStatus->isCurrent() && self::canGovern($item, $trust, $effectiveAt, $productId);

        return static function (string $anchor) use ($sections, $itemStatus, $itemSuccessor, $canGovern): array {
            $declaration = is_array($sections) ? ($sections[$anchor] ?? null) : null;
            $sectionStatus = is_array($declaration) ? self::sectionStatus($declaration) : null;
            $successor = is_array($declaration) ? ($declaration['superseded_by'] ?? null) : null;
            $status = $itemStatus->isCurrent() ? ($sectionStatus ?? $itemStatus) : $itemStatus;

            return [
                'status' => $status->value,
                'superseded_by' => is_string($successor) && trim($successor) !== '' ? trim($successor) : $itemSuccessor,
                'authority' => $status->isCurrent() && $canGovern ? 'governing' : 'evidence',
            ];
        };
    }

    /** @param  array<mixed>  $declaration */
    private static function sectionStatus(array $declaration): ItemStatusEnum
    {
        $successor = $declaration['superseded_by'] ?? null;
        if (is_string($successor) && trim($successor) !== '') {
            return ItemStatusEnum::Superseded;
        }

        $status = $declaration['status'] ?? null;

        return is_string($status) ? ItemStatusEnum::tryFrom(strtolower(trim($status))) ?? ItemStatusEnum::Draft : ItemStatusEnum::Active;
    }

    public static function declaredProduct(Item $item): ?string
    {
        $product = $item->frontmatter['product'] ?? null;

        return is_string($product) && $product !== '' && $product !== 'fleet' ? $product : null;
    }

    /** Legacy rules in the rules area still require an explicit severity and trusted source. */
    public static function isRule(Item $item): bool
    {
        return ($item->severity ?? null) !== null && ($item->type === 'rule' || ($item->type === 'note' && $item->area === 'rules'));
    }

    public static function policyScope(Item $item): ?string
    {
        if (! self::isRule($item) && ! in_array($item->type, ['rule', 'decision'], true)) {
            return null;
        }

        return $item->product_id !== null || self::declaredProduct($item) !== null || ($item->applies_to['products'] ?? []) !== []
            ? 'product'
            : 'fleet';
    }

    /**
     * Product selectors have already been matched against the item query. Other conditions
     * still require information the request does not supply.
     */
    public static function canGovern(Item $item, string $trust, DateTimeInterface $effectiveAt, ?string $productId): bool
    {
        $scope = self::policyScope($item);

        return ($item->type === 'decision' || self::isRule($item))
            && $trust === TrustLevelEnum::Authoritative->value
            && ! HiddenMarkupScanner::hasHiddenMarkup($item->summary ?? $item->title)
            && $item->status->isCurrent()
            && ! in_array($item->frontmatter['status'] ?? null, ['proposed', 'in_review'], true)
            && ! ($item->effective_date ?? null)?->greaterThan($effectiveAt)
            && ! self::hasOtherConditions($item)
            && ($scope === 'fleet' || $productId !== null);
    }

    /** A product selection cannot settle path, language or task conditions. Invalid conditions fail closed. */
    public static function hasOtherConditions(Item $item): bool
    {
        return (($item->applies_to ?? null) === null && array_key_exists('applies_to', $item->frontmatter ?? []))
            || array_diff_key($item->applies_to ?? [], ['products' => true]) !== [];
    }

    /** @return array{statement: string, is_truncated: bool} */
    public static function ruleStatement(Item $item): array
    {
        return [
            'statement' => $item->summary ?? $item->title,
            // Older revisions store the generated summary with its truncation marker only.
            'is_truncated' => blank($item->frontmatter['summary'] ?? null)
                && $item->summary !== null && $item->summary !== $item->title
                && MarkdownStructureParser::hasSummaryTruncationMarker($item->summary),
        ];
    }

    /** A note with mixed section lifecycle cannot replace another whole policy. */
    public static function canOverride(Item $item, string $trust, DateTimeInterface $effectiveAt, string $productId): bool
    {
        return self::canGovern($item, $trust, $effectiveAt, $productId) && self::hasCurrentSections($item);
    }

    /**
     * A mixed-lifecycle item cannot project a whole-note statement into context rules. Its
     * individual sections still carry their respective status and can be retrieved.
     */
    public static function canProjectWholeRule(Item $item): bool
    {
        if (! self::isRule($item) || self::canonicalKey($item) !== $item->stable_key
            || in_array($item->frontmatter['status'] ?? null, ['proposed', 'in_review'], true)) {
            return false;
        }

        return self::hasCurrentSections($item);
    }

    private static function hasCurrentSections(Item $item): bool
    {
        $sections = $item->frontmatter['sections'] ?? null;
        if (is_array($sections)) {
            foreach ($sections as $section) {
                if (is_array($section) && ! self::sectionStatus($section)->isCurrent()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A mirror must have equal section text and the same scope, visibility and policy. By
     * default equality only collapses within one source. A declared canonical key joins copies
     * across sources after both have been authorized and checked against their current trust.
     *
     * @return Closure(ItemSection, SectionPolicy): SectionMirror
     */
    public static function sectionMirror(Item $item, string $trust): Closure
    {
        $canonical = self::canonicalKey($item);
        $sourceId = $item->source_id;
        $isGenerated = $canonical !== $item->stable_key || str_starts_with($item->path, 'docs/agents/');
        $scope = [
            $item->organisation_id, $item->company_id, $item->product_id, $item->visibility->value, $item->area, self::declaredProduct($item),
            $trust, $item->type, $item->applies_to ?? null, ($item->effective_date ?? null)?->toDateString(),
            ($item->severity ?? null)?->value,
        ];

        return static function (ItemSection $section, array $metadata) use ($scope, $sourceId, $canonical, $isGenerated): array {
            $attributes = $section->getAttributes();
            $text = array_key_exists('mirror_text', $attributes) ? $attributes['mirror_text'] : ($section->markdown ?? $section->body);
            $fingerprint = is_string($text)
                ? hash('sha256', trim(preg_replace('/^[ \t]*<!--.*?-->[ \t]*(?:\R|$)/ms', '', $text) ?? $text))
                : $section->embedding_input_hash;
            $sectionScope = [...$scope, $metadata, $section->heading, $fingerprint];

            return [
                'mirror' => hash('sha256', serialize([$sourceId, ...$sectionScope])),
                'canonical' => hash('sha256', serialize([$canonical, ...$sectionScope])),
                'is_generated' => $isGenerated,
            ];
        };
    }

    private static function canonicalKey(Item $item): string
    {
        $key = $item->frontmatter['canonical_key'] ?? null;

        return is_string($key) && trim($key) !== '' ? trim($key) : $item->stable_key;
    }
}
