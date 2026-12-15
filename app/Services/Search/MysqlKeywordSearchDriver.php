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
 * MySQL keyword search ranks distinct word prefixes using the frequency within eligible sections.
 */
final class MysqlKeywordSearchDriver implements SearchIndexContract
{
    private const int SNIPPET_LENGTH = 160;

    private const string SECTION_TEXT = "CONCAT_WS(' ', items.title, item_sections.heading, item_sections.body)";

    private const string WORD_START = '(?<![[:alnum:]_])';

    /** Bound transferred text while leaving room to trim leading whitespace in PHP. */
    private const int SNIPPET_PREFIX_LENGTH = 1024;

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
        $terms = SearchQueryData::terms($query, isUnderscorePartOfWord: true);

        if ($terms === []) {
            return [];
        }

        $limit = max(1, min(50, $limit));

        // ponytail: scan only eligible sections. Use the MySQL FULLTEXT index from #24 when it ships.
        $ranked = DB::table('item_sections')->useWritePdo()
            // Materialize eligible IDs once, so authorization runs per item instead of per section.
            ->joinSub((clone $allowedItems)->distinct(), 'allowed_items', 'allowed_items.id', '=', 'item_sections.item_id')
            ->join('items', 'items.id', '=', 'item_sections.item_id')
            ->select(['item_sections.id as section_id', 'item_sections.item_id']);

        if ($area !== null && $area !== '') {
            $ranked->where('items.area', $area);
        }

        $terms = [...$terms, ...SearchQueryData::phrases($query, isUnderscorePartOfWord: true)];
        $features = $this->prefixFeatures($ranked->addSelect('item_sections.token_estimate as tokens'), $terms);
        $scores = app(KeywordCoverageService::class)->rank($features, count($terms));
        $ranked = DB::query()->useWritePdo()->fromSub($scores, 'keyword_scores')
            ->where('score', '>', 0)
            ->orderByDesc('score')
            ->orderBy('section_id')
            ->limit($limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2);

        $matches = DB::query()->useWritePdo()->fromSub($ranked, 'ranked_sections')
            ->join('item_sections', 'item_sections.id', '=', 'ranked_sections.section_id')
            ->select('ranked_sections.*')
            ->selectRaw('LEFT(item_sections.body, ?) AS snippet_prefix', [self::SNIPPET_PREFIX_LENGTH])
            ->orderByDesc('ranked_sections.score')
            ->orderBy('ranked_sections.section_id')
            ->get()->map(static fn (object $section): array => [
                'section_id' => (string) $section->section_id,
                'item_id' => (string) $section->item_id,
                'snippet' => mb_substr(trim((string) $section->snippet_prefix), 0, self::SNIPPET_LENGTH),
                'score' => (float) $section->score,
            ]);

        return $this->hits->hydrate($perimeter, array_values($matches->all()), $limit, $policyRanking);
    }

    /**
     * Normalize ASCII sections once for bytewise prefix checks. Keep ICU's Unicode
     * word boundaries and case folding whenever the terms or the section need them.
     *
     * @param  list<string>  $terms
     */
    private function prefixFeatures(Builder $ranked, array $terms): Builder
    {
        $usesAsciiPath = mb_check_encoding(implode('', $terms), 'ASCII');
        if ($usesAsciiPath) {
            $text = 'CONVERT('.self::SECTION_TEXT.' USING utf8mb4)';
            // LIMIT prevents the lateral expression from being inlined into every term check.
            $ranked->joinLateral(DB::query()->selectRaw("
                CASE WHEN OCTET_LENGTH($text) = CHAR_LENGTH($text) THEN
                    CAST(CONCAT(' ', REGEXP_REPLACE(LOWER($text COLLATE utf8mb4_bin), '[^a-z0-9_ ]+', ' ', 1, 0, 'c')) AS BINARY)
                END AS ascii_words
            ")->limit(1), 'keyword_text');
        }

        foreach ($terms as $position => $term) {
            $prefix = self::WORD_START.str_replace(' ', '[^[:alnum:]_]+', $term);
            $regex = 'REGEXP_LIKE('.self::SECTION_TEXT.", ?, 'i')";
            if ($usesAsciiPath && ! str_contains($term, ' ')) {
                $ranked->selectSub("SELECT IF(keyword_text.ascii_words IS NULL, $regex,
                    LOCATE(CAST(? AS BINARY), keyword_text.ascii_words) > 0)", 'term_'.$position)
                    ->addBinding([$prefix, ' '.$term], 'select');
            } else {
                $ranked->selectSub("SELECT $regex", 'term_'.$position)->addBinding($prefix, 'select');
            }

            $ranked->selectSub("SELECT REGEXP_LIKE(CONCAT_WS(' ', items.title, item_sections.heading), ?, 'i')", 'topic_'.$position)
                ->addBinding($prefix, 'select');
        }

        return $ranked;
    }
}
