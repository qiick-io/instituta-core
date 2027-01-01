<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Services\SearchHitHydratorService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SQLite FTS5 driver for default install and Pest.
 * Vendor SQL stays in this class.
 */
final class SqliteFts5SearchDriver implements SearchIndexContract
{
    use SearchesRulesSeparatelyTrait;

    /** Normalize the complementary scores before comparing sections in the authorized pool. */
    private const float COVERAGE_SHARE = 0.65;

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
        $table = 'keyword_'.bin2hex(random_bytes(8));
        $this->indexCandidates($table, $allowedItems, $terms, $area);

        try {
            $rows = $this->rankCandidates($table, $terms, $wordCount, $limit);
        } finally {
            DB::statement("DROP TABLE temp.$table");
        }

        return $this->hits->hydrate($perimeter, $rows, $limit, $policyRanking, $wordCount);
    }

    /**
     * FTS5 BM25 uses table-wide frequency and length statistics. Build its vocabulary from
     * authorized matches only, so hidden sections cannot change an observable score or rank.
     *
     * @param  list<string>  $terms
     */
    private function indexCandidates(string $table, Builder $allowedItems, array $terms, ?string $area): void
    {
        $allowedItemsSql = $allowedItems->toSql();
        $bindings = [$this->match($terms), ...$allowedItems->getBindings()];
        $areaSql = '';
        if ($area !== null && $area !== '') {
            $areaSql = ' AND i.area = ?';
            $bindings[] = $area;
        }

        DB::statement("CREATE VIRTUAL TABLE temp.$table USING fts5(section_id UNINDEXED, item_id UNINDEXED, tokens UNINDEXED, title, summary, heading, body)");

        try {
            DB::insert(
                <<<SQL
                INSERT INTO temp.$table (section_id, item_id, tokens, title, summary, heading, body)
                SELECT f.section_id, f.item_id, s.token_estimate, f.title, f.summary, f.heading, f.body
                FROM item_sections_fts f
                INNER JOIN items i ON i.id = f.item_id
                INNER JOIN item_sections s ON s.id = f.section_id
                WHERE item_sections_fts MATCH ? AND s.lesson_revision_id IS NULL
                  AND f.item_id IN ({$allowedItemsSql})
                  {$areaSql}
                SQL,
                $bindings,
            );
        } catch (\Throwable $exception) {
            DB::statement("DROP TABLE temp.$table");

            throw $exception;
        }
    }

    /**
     * Distinct weighted matches reward coverage. The title and heading carry topic evidence
     * independently of repetitive body hits. BM25 supplies additional term and length relevance.
     *
     * @param  list<string>  $terms
     * @return list<array{section_id: string, item_id: string, snippet: string, score: float, keyword_matches: int}>
     */
    private function rankCandidates(string $table, array $terms, int $wordCount, int $limit): array
    {
        $termQueries = [];
        $bindings = [];
        foreach ($terms as $position => $term) {
            $prefix = $this->prefix($term);
            $termQueries[] = "SELECT rowid, $position AS term, 0 AS local_match, 0 AS topical FROM temp.$table WHERE $table MATCH ?";
            $termQueries[] = "SELECT rowid, $position AS term, 1 AS local_match, 0 AS topical FROM temp.$table WHERE $table MATCH ?";
            $termQueries[] = "SELECT rowid, $position AS term, 1 AS local_match, 1 AS topical FROM temp.$table WHERE $table MATCH ?";
            array_push($bindings, $prefix, '{heading body} : '.$prefix, 'heading : '.$prefix);
        }

        $matchesSql = implode(' UNION ALL ', $termQueries);
        $lengthPivot = SearchQueryData::BODY_LENGTH_PIVOT;
        $termCount = count($terms);
        $headingWeight = SearchQueryData::HEADING_WEIGHT;
        $coverageShare = self::COVERAGE_SHARE;

        $rows = DB::selectFromWriteConnection(
            <<<SQL
            WITH probes AS ($matchesSql),
            matches AS MATERIALIZED (
                SELECT rowid, term, max(local_match) AS local_match, max(topical) AS topical
                FROM probes GROUP BY rowid, term
            ),
            weights AS (
                SELECT term, 0.5 + ln((1.0 + (SELECT count(*) FROM temp.$table)) / (1.0 + count(*))) AS idf
                FROM matches GROUP BY term
            ),
            coverage AS (
                SELECT rowid, sum(term < {$wordCount}) AS keyword_matches,
                    sum(weights.idf * (0.25 + 0.75 * local_match + 0.75 * topical))
                    * (1.0 + sum(local_match) * 1.0 / {$termCount}) AS strength
                FROM matches JOIN weights USING (term) GROUP BY rowid
            ),
            lexical AS MATERIALIZED (
                SELECT rowid, section_id, item_id, tokens,
                    (length(highlight($table, 3, ' ', '')) - length(coalesce(title, '')))
                    + (length(highlight($table, 4, ' ', '')) - length(coalesce(summary, '')))
                    + {$headingWeight} * (length(highlight($table, 5, ' ', '')) - length(coalesce(heading, '')))
                    + (length(highlight($table, 6, ' ', '')) - length(coalesce(body, '')))
                        / max(1.0, tokens / {$lengthPivot}.0) / max(1.0, tokens / {$lengthPivot}.0) AS local_matches,
                    -bm25($table, 0, 0, 0, 0.6, 0.2, 2.5, 1.0) AS relevance
                FROM temp.$table WHERE $table MATCH ?
            ),
            components AS (
                SELECT lexical.rowid, lexical.section_id, lexical.item_id, lexical.local_matches, coverage.keyword_matches,
                    coverage.strength / max(1.0, lexical.tokens / {$lengthPivot}.0) + 0.2 * lexical.relevance AS weighted_matches
                FROM lexical JOIN coverage ON coverage.rowid = lexical.rowid
            ),
            ranked AS MATERIALIZED (
                SELECT rowid, section_id, item_id, keyword_matches,
                    {$coverageShare} * weighted_matches / max(weighted_matches) OVER ()
                    + (1.0 - {$coverageShare}) * local_matches / max(1.0, max(local_matches) OVER ()) AS score
                FROM components
                ORDER BY score DESC, section_id LIMIT ?
            )
            SELECT ranked.section_id, ranked.item_id, ranked.score, ranked.keyword_matches,
                snippet($table, 6, '', '', '…', 12) AS snippet
            FROM temp.$table JOIN ranked ON ranked.rowid = $table.rowid
            WHERE $table MATCH ?
            ORDER BY ranked.score DESC, ranked.section_id
            SQL,
            [
                ...$bindings,
                $this->match($terms),
                $limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2,
                $this->match($terms),
            ],
        );

        return array_values(array_map(static fn (\stdClass $row): array => [
            'section_id' => (string) $row->section_id,
            'item_id' => (string) $row->item_id,
            'snippet' => (string) $row->snippet,
            'score' => (float) $row->score,
            'keyword_matches' => (int) $row->keyword_matches,
        ], $rows));
    }

    /** @param  list<string>  $terms */
    private function match(array $terms): string
    {
        return implode(' OR ', array_map($this->prefix(...), $terms));
    }

    private function prefix(string $term): string
    {
        $words = explode(' ', $term);
        if (count($words) !== 2) {
            $variants = SearchQueryData::prefixVariants($term);
            if (count($variants) === 1) {
                return '"'.$term.'"*';
            }

            return '('.implode(' OR ', array_map(static fn (string $variant): string => '"'.$variant.'"*', $variants)).')';
        }

        // Adjacent query words can be separated by a few words in a relevant passage.
        return '(NEAR("'.$words[0].'"* "'.$words[1].'"*, 4))';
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
