<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Services\KeywordCoverageService;
use App\Services\SearchHitHydratorService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL full-text reference driver (tsvector / GIN, language-neutral `simple` configuration, any-term prefix queries).
 * Vendor SQL stays in this class.
 */
final class PgsqlFullTextSearchDriver implements SearchIndexContract
{
    use SearchesRulesSeparatelyTrait;

    public function __construct(
        private readonly SearchHitHydratorService $hits = new SearchHitHydratorService,
    ) {}

    public function search(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        ?string $area = null,
        int $limit = 20,
        ?ProductPolicyRankingData $policyRanking = null,
    ): array {
        $terms = SearchQueryData::terms($query);
        if ($terms === []) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $wordCount = count($terms);
        $terms = [...$terms, ...SearchQueryData::phrases($query)];
        $prefixes = array_map(static fn (string $term): string => '('.implode(' | ', array_map(
            static fn (string $variant): string => "'".str_replace(' ', "' <-> '", $variant)."':*",
            SearchQueryData::prefixVariants($term),
        )).')', $terms);
        $tsQuery = implode(' | ', $prefixes);
        $features = DB::table('item_sections')->useWritePdo()
            ->join('items', 'items.id', '=', 'item_sections.item_id')
            ->whereNull('item_sections.lesson_revision_id')
            ->select(['item_sections.id as section_id', 'item_sections.item_id', 'item_sections.token_estimate as tokens'])
            ->whereRaw("item_sections.search_vector @@ to_tsquery('simple', ?)", [$tsQuery])
            ->whereIn('item_sections.item_id', $allowedItems);

        if ($area !== null && $area !== '') {
            $features->where('items.area', $area);
        }

        foreach ($prefixes as $position => $prefix) {
            $features->selectSub("SELECT (item_sections.search_vector @@ to_tsquery('simple', ?))::integer", 'term_'.$position)
                ->addBinding($prefix, 'select');
            $features->selectSub("SELECT (to_tsvector('simple', concat_ws(' ', items.title, item_sections.heading))
                @@ to_tsquery('simple', ?))::integer", 'topic_'.$position)->addBinding($prefix, 'select');
        }

        $ranked = app(KeywordCoverageService::class)->rank($features, $wordCount, count($terms))
            ->orderByDesc('score')
            ->orderBy('section_id')
            ->limit($limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2);

        $matches = DB::query()->useWritePdo()->fromSub($ranked, 'ranked_sections')
            ->join('item_sections', 'item_sections.id', '=', 'ranked_sections.section_id')
            ->select('ranked_sections.*')
            ->selectRaw("ts_headline('simple', item_sections.body, to_tsquery('simple', ?),
                'MaxWords=20, MinWords=5, MaxFragments=1') AS snippet", [$tsQuery])
            ->orderByDesc('ranked_sections.score')
            ->orderBy('ranked_sections.section_id')
            ->get()
            ->map(static fn (object $row): array => [
                'section_id' => (string) $row->section_id,
                'item_id' => (string) $row->item_id,
                'snippet' => (string) $row->snippet,
                'score' => (float) $row->score,
                'keyword_matches' => (int) $row->keyword_matches,
            ]);

        return $this->hits->hydrate($perimeter, array_values($matches->all()), $limit, $policyRanking, $wordCount);
    }

    public function searchWithRules(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        Builder $allowedRules,
        int $limit = 20,
        ?ProductPolicyRankingData $policyRanking = null,
    ): array {
        return $this->searchSeparately($perimeter, $query, $allowedItems, $allowedRules, $limit, $policyRanking);
    }
}
