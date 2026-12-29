<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\VisibilityEnum;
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
 *
 * @phpstan-type RankedHit array{
 *     id: string, overridden_for_product: bool, status: string, superseded_by: string|null, authority: 'governing'|'evidence',
 *     anchor: string, heading: string, token_estimate: int, snippet: string, score: float,
 *     _item: array{stable_key: string, title: string, summary: string, type: string, area: string,
 *         product_id: string|null, policy_scope: string|null, resolution_conflict?: bool, trust: string, _visibility: VisibilityEnum,
 *         citation: array{source: string, path: string, section: string|null, commit: string|null, uri: string, revision_id?: string}},
 *     _mirror: array{mirror: string, canonical: string, is_generated: bool}, _navigation: bool,
 *     _has_keyword_coverage?: bool
 * }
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
        return $this->expand($this->projector($item, $trust, $effectiveAt, $policyRanking)($section->getAttributes(), $snippet, $score));
    }

    /**
     * Share item fields and citation across matching sections until the ranking selects which hits to return.
     *
     * @return Closure(array<string, mixed>, string, float): RankedHit
     */
    public function projector(Item $item, string $trust, DateTimeInterface $effectiveAt, ?ProductPolicyRankingData $policyRanking): Closure
    {
        $sectionPolicy = SectionRetrievalService::sectionPolicy($item, $trust, $effectiveAt, $policyRanking?->productFor($item));
        $sectionMirror = SectionRetrievalService::sectionMirror($item, $trust);
        $isOverridden = isset($policyRanking?->overriddenItems[$item->id]);
        $hasConflict = $policyRanking?->hasConflict($item) ?? false;
        $isPolicyNote = $trust === 'authoritative' && in_array($item->type, ['rule', 'decision', 'convention'], true);
        $itemId = $item->id;

        $itemFields = [
            'stable_key' => $item->stable_key,
            'title' => $item->title,
            'summary' => $item->summary ?? '',
            'type' => $item->type,
            'area' => $item->area,
            'product_id' => $item->product_id,
            'policy_scope' => SectionRetrievalService::policyScope($item),
            ...($hasConflict ? ['resolution_conflict' => true] : []),
            'trust' => $trust,
            'citation' => $item->citation(),
            '_visibility' => $item->visibility,
        ];

        return function (array $section, string $snippet, float $score) use ($sectionPolicy, $sectionMirror, $isOverridden, $hasConflict, $isPolicyNote, $itemId, $itemFields): array {
            $anchor = (string) $section['anchor'];
            $heading = (string) $section['heading'];
            $tokens = (int) $section['token_estimate'];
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

            $text = $section['mirror_text'] ?? $section['markdown'] ?? $section['body'] ?? '';
            if (is_string($text) && preg_match('/\A#{1,6} [^\r\n]+\z/', trim($text)) === 1) {
                $score *= self::HEADING_ONLY_WEIGHT;
            }

            return [
                'id' => $itemId,
                'overridden_for_product' => $isOverridden,
                ...$metadata,
                'anchor' => $anchor,
                'heading' => $heading,
                'token_estimate' => $tokens,
                'snippet' => $snippet,
                'score' => round($score, 6),
                '_item' => $itemFields,
                '_navigation' => $this->isNavigation($heading, $text),
                '_mirror' => $sectionMirror($section, $metadata),
            ];
        };
    }

    /**
     * @param  RankedHit  $hit
     * @return SearchHit
     */
    private function expand(array $hit): array
    {
        $item = $hit['_item'];
        unset($hit['_item']);
        $item['citation']['section'] = $hit['anchor'];

        return [...$item, ...$hit];
    }

    /**
     * Sort by lifecycle before the result limit and keep the canonical citation for equal copies.
     *
     * @param  list<SearchHit>  $hits
     * @return list<SearchHit>
     */
    public function bestHits(array $hits, int $limit): array
    {
        $kept = [];
        foreach ($this->bestPositions($hits, $limit, []) as $position => $chosen) {
            $hit = $hits[$chosen];
            $hit['score'] = $hits[$position]['score'];
            if (isset($hits[$position]['_relevance'])) {
                $hit['_relevance'] = $hits[$position]['_relevance'];
            }
            $kept[] = $hit;
        }

        return $kept;
    }

    /**
     * @param  array<int, RankedHit>  $hits
     * @param  array<int, float>  $scores  Optional scores from a second corpus keyed by hit position.
     * @return list<SearchHit>
     */
    public function bestRankedHits(array $hits, int $limit, array $scores = []): array
    {
        $kept = [];
        foreach ($this->bestPositions($hits, $limit, $scores) as $position => $chosen) {
            $hit = $hits[$chosen];
            $hit['score'] = $scores[$position] ?? $hits[$position]['score'];
            $kept[] = $this->expand($hit);
        }

        return $kept;
    }

    /**
     * A generated hit supplies its score and the canonical hit supplies its citation and text.
     *
     * @param  array<int, SearchHit|RankedHit>  $hits
     * @param  array<int, float>  $scores
     * @return array<int, int> Kept positions mapped to the hits they cite, in result order.
     */
    private function bestPositions(array $hits, int $limit, array $scores): array
    {
        $positions = array_keys($hits);
        usort($positions, static function (int $leftPosition, int $rightPosition) use ($hits, $scores): int {
            $left = $hits[$leftPosition];
            $right = $hits[$rightPosition];

            return (int) ($left['_navigation'] ?? false) <=> (int) ($right['_navigation'] ?? false)
                ?: (int) ($right['status'] === 'active') <=> (int) ($left['status'] === 'active')
                ?: (int) $left['overridden_for_product'] <=> (int) $right['overridden_for_product']
                ?: ($scores[$rightPosition] ?? $right['score']) <=> ($scores[$leftPosition] ?? $left['score']);
        });

        $canonical = [];
        foreach ($positions as $position) {
            $mirror = $hits[$position]['_mirror'];
            if (! $mirror['is_generated']) {
                $canonical[$mirror['canonical']] ??= $position;
                $canonical[$mirror['mirror']] ??= $position;
            }
        }

        $kept = [];
        $seen = [];
        $sectionsPerItem = [];
        foreach ($positions as $position) {
            $mirror = $hits[$position]['_mirror'];
            $chosen = $mirror['is_generated'] ? ($canonical[$mirror['canonical']] ?? $canonical[$mirror['mirror']] ?? $position) : $position;
            $hit = $hits[$chosen];

            $key = $hit['_mirror']['mirror'];
            $count = $sectionsPerItem[$hit['id']] ?? 0;
            if (isset($seen[$key]) || $count >= self::MAX_SECTIONS_PER_ITEM) {
                continue;
            }

            $seen[$key] = true;
            $sectionsPerItem[$hit['id']] = $count + 1;
            $kept[$position] = $chosen;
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
