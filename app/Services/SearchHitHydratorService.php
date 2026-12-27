<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Models\Item;
use App\Models\ItemSection;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Turns raw section matches from a search driver into contract hits (#216): one hit per matching
 * section, with its anchor and heading, so an agent can open it with `get_section` directly. At
 * most {@see self::MAX_SECTIONS_PER_ITEM} sections per item, so one long item does not fill the
 * list. Shared by the keyword and semantic search implementations.
 *
 * @phpstan-import-type SearchHit from SearchIndexContract
 */
final class SearchHitHydratorService
{
    public const int MAX_SECTIONS_PER_ITEM = 2;

    /** Relevant short rules get a small advantage over references with similar keyword matches. */
    private const float GOVERNING_RULE_WEIGHT = 1.35;

    private const float POLICY_NOTE_WEIGHT = 1.20;

    /** Keep navigational headings below sections that contain an answer. */
    private const float HEADING_ONLY_WEIGHT = 0.25;

    /**
     * @param  list<array{section_id: string, item_id: string, snippet: string, score: float, keyword_matches?: int}>  $matches  best first
     * @return list<SearchHit>
     */
    public function hydrate(PerimeterData $perimeter, array $matches, int $limit, ?ProductPolicyRankingData $policyRanking = null, ?int $wordCount = null): array
    {
        return $this->hydratePools($perimeter, [$matches], $limit, $policyRanking, $wordCount)[0];
    }

    /**
     * Hydrate rankings of the same search with one read of their items and sections.
     *
     * @param  non-empty-list<list<array{section_id: string, item_id: string, snippet: string, score: float, keyword_matches?: int}>>  $pools  each best first
     * @return non-empty-list<list<SearchHit>>
     */
    public function hydratePools(PerimeterData $perimeter, array $pools, int $limit, ?ProductPolicyRankingData $policyRanking = null, ?int $wordCount = null): array
    {
        $matches = array_merge(...$pools);
        if ($matches === []) {
            return array_map(static fn (): array => [], $pools);
        }

        $trust = app(SourceTrustService::class);
        $items = $trust->withCurrentLevel(Item::query()->withinPerimeter($perimeter)
            ->whereIn('id', array_column($matches, 'item_id'))
            ->select(['id', 'organisation_id', 'company_id', 'product_id', 'source_id', 'stable_key', 'title', 'summary',
                'status', 'superseded_by', 'path', 'commit', 'trust_level', 'visibility', 'type', 'area', 'frontmatter', 'resolution_key',
                'effective_date', 'applies_to', 'severity']))
            ->get()->keyBy('id');
        $sections = ItemSection::query()->useWritePdo()->whereIn('item_id', $items->modelKeys())
            ->whereIn('id', array_column($matches, 'section_id'))
            ->select(['id', 'item_id', 'anchor', 'heading', 'token_estimate', 'embedding_input_hash'])
            ->selectRaw('CASE WHEN LENGTH(COALESCE(markdown, body)) <= ? THEN COALESCE(markdown, body) END AS mirror_text',
                [SectionRetrievalService::MIRROR_TEXT_LIMIT])
            ->get()
            ->keyBy('id');

        $effectiveAt = now();

        return array_map(fn (array $pool): array => $this->bestHits(
            $this->poolHits($pool, $items, $sections, $effectiveAt, $policyRanking, $wordCount), $limit,
        ), $pools);
    }

    /**
     * @param  list<array{section_id: string, item_id: string, snippet: string, score: float, keyword_matches?: int}>  $matches
     * @param  Collection<array-key, Item>  $items
     * @param  Collection<array-key, ItemSection>  $sections
     * @return list<SearchHit>
     */
    private function poolHits(array $matches, Collection $items, Collection $sections, DateTimeInterface $effectiveAt, ?ProductPolicyRankingData $policyRanking, ?int $wordCount): array
    {
        $trust = app(SourceTrustService::class);
        $hits = [];
        foreach ($matches as $match) {
            /** @var Item|null $item */
            $item = $items->get($match['item_id']);
            if ($item === null) {
                continue;
            }

            /** @var ItemSection|null $section */
            $section = $sections->get($match['section_id']);

            if ($section === null || $section->item_id !== $item->id) {
                continue;
            }

            $hit = $this->hit($item, $section, $trust->flag($item), $match['snippet'], $match['score'], $effectiveAt, $policyRanking);
            if ($wordCount !== null && isset($match['keyword_matches'])) {
                $hit['_has_keyword_coverage'] = $match['keyword_matches'] >= min(2, $wordCount);
            }

            $hits[] = $hit;
        }

        return $hits;
    }

    /** @return SearchHit */
    public function hit(Item $item, ItemSection $section, string $trust, string $snippet, float $score, DateTimeInterface $effectiveAt, ?ProductPolicyRankingData $policyRanking = null): array
    {
        return $this->projector($item, $trust, $effectiveAt, $policyRanking)($section, $snippet, $score);
    }

    /**
     * Prepare the item's shared policy, citation and mirror scope once for a scan of its sections.
     *
     * @return Closure(ItemSection, string, float): SearchHit
     */
    public function projector(Item $item, string $trust, DateTimeInterface $effectiveAt, ?ProductPolicyRankingData $policyRanking): Closure
    {
        $sectionPolicy = SectionRetrievalService::sectionPolicy($item, $trust, $effectiveAt, $policyRanking?->productFor($item));
        $sectionMirror = SectionRetrievalService::sectionMirror($item, $trust);
        $isOverridden = isset($policyRanking?->overriddenItems[$item->id]);
        $hasConflict = $policyRanking?->hasConflict($item) ?? false;
        $isPolicyNote = $trust === 'authoritative' && in_array($item->type, ['rule', 'decision', 'convention'], true);
        $citation = $item->citation();
        $visibility = $item->visibility;

        $itemFields = [
            'id' => $item->id,
            'stable_key' => $item->stable_key,
            'title' => $item->title,
            'summary' => $item->summary ?? '',
            'type' => $item->type,
            'area' => $item->area,
            'product_id' => $item->product_id,
            'policy_scope' => SectionRetrievalService::policyScope($item),
            'overridden_for_product' => $isOverridden,
            ...($hasConflict ? ['resolution_conflict' => true] : []),
        ];

        return function (ItemSection $section, string $snippet, float $score) use ($sectionPolicy, $sectionMirror, $isOverridden, $hasConflict, $isPolicyNote, $citation, $visibility, $itemFields, $trust): array {
            $anchor = $section->anchor;
            $heading = $section->heading;
            $tokens = $section->token_estimate;
            $metadata = $sectionPolicy($anchor);
            if ($isOverridden || $hasConflict) {
                $metadata['authority'] = 'evidence';
            }

            if (! $isOverridden && $metadata['status'] === 'active') {
                if ($metadata['authority'] === 'governing' && $tokens <= SectionRetrievalService::SHORT_SECTION_MAX_TOKENS) {
                    $score *= self::GOVERNING_RULE_WEIGHT;
                } elseif ($isPolicyNote) {
                    $score *= self::POLICY_NOTE_WEIGHT;
                }
            }

            $text = $section->getAttributes()['mirror_text'] ?? $section->markdown ?? $section->body ?? '';
            if (is_string($text) && preg_match('/\A#{1,6} [^\r\n]+\z/', trim($text)) === 1) {
                $score *= self::HEADING_ONLY_WEIGHT;
            }

            return [
                ...$itemFields,
                ...$metadata,
                'anchor' => $anchor,
                'heading' => $heading,
                'token_estimate' => $tokens,
                'snippet' => $snippet,
                'trust' => $trust,
                'score' => round($score, 6),
                'citation' => [...$citation, 'section' => $anchor],
                '_visibility' => $visibility,
                '_navigation' => $this->isNavigation($heading, $text),
                '_mirror' => $sectionMirror($section, $metadata),
            ];
        };
    }

    /**
     * Sort by lifecycle before the result limit and keep the canonical citation for equal copies.
     *
     * @param  list<SearchHit>  $hits
     * @return list<SearchHit>
     */
    public function bestHits(array $hits, int $limit): array
    {
        usort($hits, static fn (array $left, array $right): int => (int) ($left['_navigation'] ?? false)
            <=> (int) ($right['_navigation'] ?? false)
            ?: (int) ($right['status'] === 'active')
            <=> (int) ($left['status'] === 'active')
            ?: (int) $left['overridden_for_product'] <=> (int) $right['overridden_for_product']
            ?: $right['score'] <=> $left['score']);

        $canonical = [];
        foreach ($hits as $index => $hit) {
            $mirror = $hit['_mirror'];
            if (! $mirror['is_generated']) {
                $canonical[$mirror['canonical']] ??= $index;
                $canonical[$mirror['mirror']] ??= $index;
            }
        }

        $kept = [];
        $seen = [];
        $sectionsPerItem = [];
        foreach ($hits as $hit) {
            $mirror = $hit['_mirror'];
            $replacement = $canonical[$mirror['canonical']] ?? $canonical[$mirror['mirror']] ?? null;
            if ($mirror['is_generated'] && $replacement !== null) {
                $hit = [...$hits[$replacement], 'score' => $hit['score'], ...array_intersect_key($hit, ['_relevance' => true])];
            }

            $key = $hit['_mirror']['mirror'];
            $count = $sectionsPerItem[$hit['id']] ?? 0;
            if (isset($seen[$key]) || $count >= self::MAX_SECTIONS_PER_ITEM) {
                continue;
            }

            $seen[$key] = true;
            $sectionsPerItem[$hit['id']] = $count + 1;
            $kept[] = $hit;
            if (count($kept) >= $limit) {
                break;
            }
        }

        return $kept;
    }

    /** Link lists are useful when browsing the item but provide no task instructions. */
    private function isNavigation(string $heading, string $text): bool
    {
        $heading = strtolower(trim($heading));
        if (! in_array($heading, ['relations', 'evidence'], true) || trim($text) === '') {
            return false;
        }

        $body = preg_replace('/\A\s*#{1,6}[^\r\n]*(?:\R|$)/', '', $text) ?? $text;
        if ($heading === 'relations') {
            // Match Basic Memory relation declarations as entire list entries.
            $body = preg_replace('/^\h*[-*+]\h+[\w-]+\h+\[\[[^\]\r\n]+\]\]\h*$/m', '', $body) ?? $body;
        }

        $body = preg_replace('/^\h*\d+[.)]\h+/m', '', $body) ?? $body;
        $linksRemoved = preg_replace('~\[\[[^\]\r\n]+\]\]|!?\[[^\]\r\n]*\](?:\([^\r\n]+?\)|\[[^\]\r\n]*\])|<?https?://[^\s>]+>?~u', '', $body) ?? $body;

        return preg_match('/\A[\p{P}\s]*\z/u', $linksRemoved) === 1;
    }
}
