<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Services\KeywordCoverageService;
use App\Services\MysqlKeywordIndexService;
use App\Services\MysqlKeywordLexemesService;
use App\Services\MysqlKeywordRankingService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SearchHitHydratorService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * MySQL keyword search ranks distinct word prefixes using the frequency within eligible sections.
 *
 * @phpstan-import-type SearchHit from SearchIndexContract
 */
final class MysqlKeywordSearchDriver implements SearchIndexContract
{
    use SearchesRulesSeparatelyTrait;

    private const int SNIPPET_LENGTH = 160;

    private const int CANDIDATE_LIMIT = 200;

    private const int PARTIAL_TERM_LIMIT = 512;

    private const int PARTIAL_STATEMENT_TIMEOUT_MS = 500;

    /** Most broad grants can authorize the entire page with one bounded key lookup. */
    private const int OVERFETCH_LIMIT = 256;

    /** A small scope can reuse its eligible item IDs across the remaining full-text probes. */
    private const int ITEM_FILTER_LIMIT = 1024;

    /** Larger bodies stay in MySQL even during the shortlisted phrase checks. */
    private const int INLINE_BODY_BYTES = 65536;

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
        $wordCount = count($terms);
        $terms = [...$terms, ...SearchQueryData::phrases($query, isUnderscorePartOfWord: true)];

        // InnoDB full-text sees committed rows only. A nested read can run inside an
        // existing write transaction and must continue to see its uncommitted changes.
        if (app(MysqlKeywordIndexService::class)->canSearchLive()) {
            if ($area !== null && $area !== '') {
                $allowedItems = (clone $allowedItems)->where('items.area', $area);
            }

            return $this->searchIndexed($perimeter, $allowedItems, null, $terms, $wordCount, $limit, $policyRanking)['hits'];
        }

        // Existing databases use the compatible path until their index has been populated.
        $ranked = DB::table('item_sections')->useWritePdo()
            ->whereNull('item_sections.lesson_revision_id')
            // Materialize eligible IDs once, so authorization runs per item instead of per section.
            ->joinSub((clone $allowedItems)->distinct(), 'allowed_items', 'allowed_items.id', '=', 'item_sections.item_id')
            ->join('items', 'items.id', '=', 'item_sections.item_id')
            ->select(['item_sections.id as section_id', 'item_sections.item_id']);

        if ($area !== null && $area !== '') {
            $ranked->where('items.area', $area);
        }

        $features = $this->prefixFeatures($ranked->addSelect('item_sections.token_estimate as tokens'), $terms);
        $scores = app(KeywordCoverageService::class)->rank($features, $wordCount, count($terms));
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
                'keyword_matches' => (int) $section->keyword_matches,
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
        $words = SearchQueryData::terms($query, isUnderscorePartOfWord: true);
        if ($words === [] || ! app(MysqlKeywordIndexService::class)->canSearchLive()) {
            return $this->searchSeparately($perimeter, $query, $allowedItems, $allowedRules, $limit, $policyRanking);
        }

        return $this->searchIndexed(
            $perimeter, $allowedItems, $allowedRules, [...$words, ...SearchQueryData::phrases($query, isUnderscorePartOfWord: true)],
            count($words), max(1, min(50, $limit)), $policyRanking,
        );
    }

    /**
     * The native score depends on the entire full-text table. Use MATCH only for membership
     * and calculate word frequencies within the authorized shortlist corpus. The rules get
     * their own shortlist and ranking, and share one read of the section bodies with all items.
     *
     * @param  non-empty-list<string>  $terms
     * @return array{hits: list<SearchHit>, rules: list<SearchHit>}
     */
    private function searchIndexed(PerimeterData $perimeter, Builder $allowedItems, ?Builder $allowedRules, array $terms, int $wordCount, int $limit, ?ProductPolicyRankingData $policyRanking): array
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        if ($organisationId === null) {
            return ['hits' => [], 'rules' => []];
        }

        $words = array_slice($terms, 0, $wordCount);
        $shortlists = [
            'hits' => $this->relevanceShortlist($organisationId, $words, $allowedItems),
            'rules' => $allowedRules === null ? [] : $this->ruleShortlist($organisationId, $words, $allowedRules),
        ];
        $sectionIds = array_values(array_unique(array_merge(...array_values($shortlists))));

        if ($sectionIds === []) {
            return ['hits' => [], 'rules' => []];
        }

        $rows = DB::table('item_sections')->useWritePdo()
            ->whereNull('item_sections.lesson_revision_id')
            ->whereIn('item_sections.id', $sectionIds)
            ->join('items', 'items.id', '=', 'item_sections.item_id')
            ->select(['item_sections.id as section_id', 'item_sections.item_id', 'item_sections.token_estimate as tokens', 'items.title', 'item_sections.heading'])
            ->selectRaw('LEFT(item_sections.body, ?) AS snippet_prefix', [self::SNIPPET_PREFIX_LENGTH])
            ->selectRaw('CASE WHEN OCTET_LENGTH(item_sections.body) <= ? THEN item_sections.body END AS short_body', [self::INLINE_BODY_BYTES])
            ->get();
        $largeSectionIds = $rows->whereNull('short_body')->pluck('section_id')->all();
        $largeMatches = $this->largeSectionMatches($largeSectionIds, $terms);
        $candidates = [];

        foreach ($rows as $row) {
            $matches = $row->short_body === null
                ? ($largeMatches[(string) $row->section_id] ?? [])
                : MysqlKeywordLexemesService::matches($terms, (string) $row->title, (string) $row->heading, (string) $row->short_body);

            $candidates[(string) $row->section_id] = [
                'section_id' => (string) $row->section_id,
                'item_id' => (string) $row->item_id,
                'snippet' => mb_substr(trim((string) $row->snippet_prefix), 0, self::SNIPPET_LENGTH),
                'tokens' => (int) $row->tokens,
                'matches' => $matches,
            ];
        }

        $pools = array_map(static fn (array $shortlist): array => array_values(array_intersect_key($candidates, array_fill_keys($shortlist, true))), $shortlists);
        $counts = array_map(static fn (array $pool): array => array_count_values(array_column($pool, 'item_id')), $pools);
        $completeGroups = $this->completeGroupFrequencies($counts);
        $rank = static fn (string $name): array => array_slice(
            app(MysqlKeywordRankingService::class)->rank($terms, $wordCount, $pools[$name], $completeGroups[$name]),
            0, $limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2,
        );
        [$hits, $rules] = $this->hits->hydratePools(
            $perimeter, [$rank('hits'), $rank('rules')], $limit, $policyRanking, $wordCount,
        );

        return ['hits' => $hits, 'rules' => $rules];
    }

    /**
     * A perimeter holds few rules, so their IDs and one bounded query replace the probes of the whole
     * brain. Joining the perimeter to the full-text query instead takes several times longer.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private function ruleShortlist(string $organisationId, array $words, Builder $allowedRules): array
    {
        $ruleIds = (clone $allowedRules)->distinct()->limit(self::ITEM_FILTER_LIMIT + 1)->pluck('id');
        if ($ruleIds->count() > self::ITEM_FILTER_LIMIT) {
            return $this->relevanceShortlist($organisationId, $words, $allowedRules);
        }

        $wordQueries = MysqlKeywordLexemesService::partialQueries($organisationId, $words);
        $isMatch = 'MATCH(mysql_keyword_sections.words) AGAINST (? IN BOOLEAN MODE)';

        return array_values(DB::table('mysql_keyword_sections')->useWritePdo()
            ->whereIn('mysql_keyword_sections.item_id', $ruleIds->all())
            ->whereRaw($isMatch, [implode(' ', $wordQueries)])
            ->orderByRaw(implode(' + ', array_fill(0, count($wordQueries), "($isMatch > 0)")).' DESC', $wordQueries)
            ->orderBy('mysql_keyword_sections.tokens')->orderBy('mysql_keyword_sections.section_id')
            ->limit(self::CANDIDATE_LIMIT)->pluck('mysql_keyword_sections.section_id')
            ->map(static fn (mixed $sectionId): string => (string) $sectionId)->all());
    }

    /**
     * Reserve the shortlist for full word coverage first, then rank partials across all bands.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private function relevanceShortlist(string $organisationId, array $words, Builder $allowedItems): array
    {
        $allowedItemIds = null;
        $wordQueries = MysqlKeywordLexemesService::partialQueries($organisationId, $words);
        $sectionIds = $this->shortlist(MysqlKeywordLexemesService::fullCoverageQuery($wordQueries), $allowedItems, [], $allowedItemIds);
        if (count($wordQueries) < 2 || count($sectionIds) === self::CANDIDATE_LIMIT) {
            return $sectionIds;
        }

        $fallback = $sectionIds;
        foreach (MysqlKeywordLexemesService::partialBandQueries($organisationId, $words) as $booleanQuery) {
            $fallback = [...$fallback, ...$this->shortlist($booleanQuery, $allowedItems, $fallback, $allowedItemIds)];
            if (count($fallback) === self::CANDIDATE_LIMIT) {
                break;
            }
        }

        // A shortlist that did not fill already contains every authorized match.
        if (count($fallback) < self::CANDIDATE_LIMIT) {
            return $fallback;
        }

        try {
            $ranked = $this->rankPartialMatches($wordQueries, $allowedItems);
        } catch (PDOException $exception) {
            if (! McpDatabaseTimeoutException::isDatabaseTimeout($exception)) {
                throw $exception;
            }

            return $fallback;
        }

        return array_slice(array_values(array_unique([...$sectionIds, ...$ranked, ...$fallback])), 0, self::CANDIDATE_LIMIT);
    }

    /**
     * Use coverage and rarity from authorized postings so longer answers to sentence
     * queries can reach the shortlist.
     *
     * @param  non-empty-list<string>  $wordQueries
     * @return list<string>
     */
    private function rankPartialMatches(array $wordQueries, Builder $allowedItems): array
    {
        $deadline = hrtime(true) + self::PARTIAL_STATEMENT_TIMEOUT_MS * 1_000_000;
        $matches = collect($this->partialPostings($wordQueries, self::PARTIAL_STATEMENT_TIMEOUT_MS))->groupBy('term');
        $capped = $matches->filter(static fn ($termMatches): bool => $termMatches->count() > self::PARTIAL_TERM_LIMIT);
        $uncapped = $matches->diffKeys($capped);
        $itemIds = $uncapped->collapse()->pluck('item_id')->unique()->all();

        $timeout = $this->partialTimeRemaining($deadline);
        $allowed = [];
        if ($itemIds !== [] && $timeout > 0) {
            $allowed = array_fill_keys($this->eligibleItemIds((clone $allowedItems)->whereIn('items.id', $itemIds), $timeout), true);
        }
        $visible = $uncapped->collapse()->filter(static fn (\stdClass $match): bool => isset($allowed[$match->item_id]))->values()->all();

        // A capped global sample says nothing about the frequency in a narrower perimeter.
        // Retry those terms with the perimeter inside the limit. Keep the completed probes
        // if the optional retry runs out of time.
        $timeout = $this->partialTimeRemaining($deadline);
        if ($capped->isNotEmpty() && $timeout > 0) {
            try {
                $visible = [...$visible, ...$this->scopedPostings(array_intersect_key($wordQueries, $capped->all()), $timeout, $allowedItems)];
            } catch (PDOException $exception) {
                if (! McpDatabaseTimeoutException::isDatabaseTimeout($exception)) {
                    throw $exception;
                }
            }
        }

        $frequencies = array_fill(0, count($wordQueries), 0);
        $sectionMatches = [];
        foreach ($visible as $match) {
            $position = (int) $match->term;
            $sectionMatches[(string) $match->section_id][$position] = false;
            $frequencies[$position]++;
        }

        $score = SearchQueryData::scopedScorer($frequencies, count($sectionMatches));
        $scores = array_map(static fn (array $matches): float => $score($matches, 0), $sectionMatches);
        ksort($scores, SORT_STRING);
        arsort($scores);

        return array_keys($scores);
    }

    /**
     * Read at most one overflow row per term.
     *
     * @param  array<int, string>  $wordQueries
     * @return list<\stdClass>
     */
    private function partialPostings(array $wordQueries, int $timeout): array
    {
        $probes = [];
        $termLimit = self::PARTIAL_TERM_LIMIT + 1;
        foreach (array_keys($wordQueries) as $position) {
            $probes[] = "(SELECT section_id, item_id, {$position} AS term FROM mysql_keyword_sections WHERE MATCH(mysql_keyword_sections.words) AGAINST (? IN BOOLEAN MODE) LIMIT $termLimit)";
        }

        $postings = implode(' UNION ALL ', $probes);

        return array_values(DB::selectFromWriteConnection(
            "SELECT /*+ MAX_EXECUTION_TIME($timeout) */ section_id, item_id, term FROM ($postings) AS partial_postings",
            array_values($wordQueries),
        ));
    }

    /**
     * Authorized postings of the terms that stay within the term limit inside the perimeter.
     * MySQL counts every term first. Another session can add matches before the second statement,
     * so that statement counts again and leaves out only the terms that have grown past the limit.
     *
     * MySQL copies the whole perimeter into each reference to it. Both statements name it once.
     * One probe per term held over 100 MiB while a sentence query was prepared.
     *
     * @param  array<int, string>  $wordQueries
     * @return list<\stdClass>
     */
    private function scopedPostings(array $wordQueries, int $timeout, Builder $allowedItems): array
    {
        $deadline = hrtime(true) + $timeout * 1_000_000;
        $eligible = (clone $allowedItems)->distinct();
        $isMatch = 'MATCH(mysql_keyword_sections.words) AGAINST (? IN BOOLEAN MODE)';
        $source = "FROM mysql_keyword_sections INNER JOIN ({$eligible->toSql()}) AS eligible_posting_items"
            ." ON eligible_posting_items.id = mysql_keyword_sections.item_id WHERE $isMatch";
        $read = static function (string $select, array $queries, int $timeout) use ($eligible): array {
            return DB::selectFromWriteConnection(
                "SELECT /*+ MAX_EXECUTION_TIME($timeout) */ $select",
                [...array_values($queries), ...$eligible->getBindings(), implode(' ', $queries)],
            );
        };

        $counts = implode(', ', array_map(static fn (int $position): string => "SUM($isMatch > 0) AS term_$position", array_keys($wordQueries)));
        $frequencies = (array) ($read("$counts $source", $wordQueries, $timeout)[0] ?? []);
        $scopedQueries = array_filter($wordQueries, static function (int $position) use ($frequencies): bool {
            $frequency = (int) ($frequencies["term_$position"] ?? 0);

            return $frequency > 0 && $frequency <= self::PARTIAL_TERM_LIMIT;
        }, ARRAY_FILTER_USE_KEY);
        $timeout = $this->partialTimeRemaining($deadline);

        if ($scopedQueries === [] || $timeout === 0) {
            return [];
        }

        $positions = array_keys($scopedQueries);
        $matches = implode(', ', array_map(static fn (int $position): string => "$isMatch > 0 AS term_$position", $positions));
        $totals = implode(', ', array_map(static fn (int $position): string => "SUM(term_$position) OVER () AS total_$position", $positions));
        $isWithinLimit = implode(' OR ', array_map(
            static fn (int $position): string => "(term_$position = 1 AND total_$position <= ".self::PARTIAL_TERM_LIMIT.')',
            $positions,
        ));
        $sections = $read("* FROM (SELECT matched.*, $totals FROM (SELECT mysql_keyword_sections.section_id, mysql_keyword_sections.item_id, $matches $source) AS matched) AS counted WHERE $isWithinLimit", $scopedQueries, $timeout);
        $postings = [];

        foreach ($sections as $section) {
            foreach ($positions as $position) {
                if ((int) $section->{"term_$position"} === 1 && (int) $section->{"total_$position"} <= self::PARTIAL_TERM_LIMIT) {
                    $postings[] = (object) ['section_id' => $section->section_id, 'item_id' => $section->item_id, 'term' => $position];
                }
            }
        }

        return $postings;
    }

    /** @return list<string> */
    private function eligibleItemIds(Builder $eligible, int $timeout): array
    {
        return array_column(DB::selectFromWriteConnection(
            "SELECT /*+ MAX_EXECUTION_TIME($timeout) */ id FROM ({$eligible->toSql()}) AS eligible_candidates",
            $eligible->getBindings(),
        ), 'id');
    }

    private function partialTimeRemaining(float $deadline): int
    {
        return max(0, (int) (($deadline - hrtime(true)) / 1_000_000));
    }

    /**
     * An early limit is safe only when the page fills the authorized shortlist or exhausts
     * the matches. Otherwise apply the full perimeter before the limit, so private rows can
     * never crowd visible candidates out, even when they dominate the first page.
     *
     * @param  list<string>  $selectedSectionIds
     * @param  list<string>|false|null  $allowedItemIds  Null until tried, false when the set cannot be reused.
     * @return list<string>
     */
    private function shortlist(string $booleanQuery, Builder $allowedItems, array $selectedSectionIds, array|false|null &$allowedItemIds): array
    {
        $limit = self::CANDIDATE_LIMIT - count($selectedSectionIds);
        $matching = DB::table('mysql_keyword_sections')->useWritePdo()
            ->whereRaw('MATCH(mysql_keyword_sections.words) AGAINST (? IN BOOLEAN MODE)', [$booleanQuery])
            ->whereNotIn('mysql_keyword_sections.section_id', $selectedSectionIds)
            ->select(['mysql_keyword_sections.section_id', 'mysql_keyword_sections.item_id'])
            ->orderBy('mysql_keyword_sections.tokens')->orderBy('mysql_keyword_sections.section_id');

        $page = (clone $matching)->limit(self::OVERFETCH_LIMIT)->get();
        if ($page->isEmpty()) {
            return [];
        }

        $allowedKeys = array_fill_keys(is_array($allowedItemIds) ? $allowedItemIds
            : (clone $allowedItems)->whereIn('items.id', $page->pluck('item_id')->unique()->all())->pluck('id')->all(), true);
        $visible = $page->filter(static fn (object $section): bool => isset($allowedKeys[$section->item_id]));

        if ($visible->count() >= $limit || $page->count() < self::OVERFETCH_LIMIT) {
            return array_values($visible->take($limit)->map(static fn (object $section): string => (string) $section->section_id)->all());
        }

        // Reuse a complete set only within one consistent snapshot. Try once, after a wide
        // page falls short, so a large perimeter never repeats a discarded ID lookup.
        if ($allowedItemIds === null) {
            $allowedItemIds = false;
            if ($allowedItems->limit === null && $allowedItems->offset === null && $allowedItems->unions === null
                && DB::transactionLevel() === 1 && DB::connection()->scalar('select @@transaction_isolation', [], false) === 'REPEATABLE-READ') {
                $itemIds = (clone $allowedItems)->distinct()->limit(self::ITEM_FILTER_LIMIT + 1)->pluck('id');
                if ($itemIds->count() <= self::ITEM_FILTER_LIMIT) {
                    $allowedItemIds = array_values($itemIds->map(static fn (mixed $itemId): string => (string) $itemId)->all());
                }
            }
        }

        if (is_array($allowedItemIds)) {
            return array_values($matching->whereIn('mysql_keyword_sections.item_id', $allowedItemIds)
                ->limit($limit)->pluck('mysql_keyword_sections.section_id')->all());
        }

        $authorized = $matching->joinSub((clone $allowedItems)->distinct(), 'allowed_items', 'allowed_items.id', '=', 'mysql_keyword_sections.item_id')
            ->limit($limit)->get();

        return array_values($authorized->map(static fn (object $section): string => (string) $section->section_id)->all());
    }

    /**
     * @param  array<int, mixed>  $sectionIds
     * @param  list<string>  $terms
     * @return array<string, array<int, bool>>
     */
    private function largeSectionMatches(array $sectionIds, array $terms): array
    {
        if ($sectionIds === []) {
            return [];
        }

        $sections = DB::table('item_sections')->useWritePdo()
            ->whereNull('item_sections.lesson_revision_id')
            ->join('items', 'items.id', '=', 'item_sections.item_id')
            ->whereIn('item_sections.id', $sectionIds)->select('item_sections.id');
        $matches = [];

        foreach ($this->prefixFeatures($sections, $terms)->get() as $row) {
            foreach (array_keys($terms) as $position) {
                if ((int) $row->{'term_'.$position} > 0) {
                    $matches[(string) $row->id][$position] = (bool) $row->{'topic_'.$position};
                }
            }
        }

        return $matches;
    }

    /**
     * The shortlists already passed the item perimeter. Use a precomputed group only when
     * the shortlist contains every document in that group, so its counts cannot include
     * either hidden material or material outside the bounded ranking corpus. One query
     * reads the groups of every shortlist.
     *
     * @template TName of string
     *
     * @param  array<TName, array<string, int>>  $shortlistedCounts  Section counts per item, for each shortlist.
     * @return array<TName, array<string, array<string, int>>>
     */
    private function completeGroupFrequencies(array $shortlistedCounts): array
    {
        $groups = [];
        foreach ($shortlistedCounts as $counts) {
            foreach ($counts as $itemId => $sectionCount) {
                $groups[$itemId.':'.$sectionCount] = ['item_id' => $itemId, 'documents' => $sectionCount];
            }
        }

        $shortlisted = DB::query()->fromRaw("JSON_TABLE(?, '$[*]' COLUMNS(item_id CHAR(36) PATH '$.item_id', documents INT PATH '$.documents')) AS picked", [
            json_encode(array_values($groups), JSON_THROW_ON_ERROR),
        ]);
        $statistics = DB::table('mysql_keyword_item_frequencies')->useWritePdo()
            ->joinSub($shortlisted, 'picked', fn ($join) => $join
                ->on('picked.item_id', '=', 'mysql_keyword_item_frequencies.item_id')
                ->on('picked.documents', '=', 'mysql_keyword_item_frequencies.documents'))
            ->select('mysql_keyword_item_frequencies.item_id', 'mysql_keyword_item_frequencies.documents', 'mysql_keyword_item_frequencies.frequencies')->get();
        $complete = array_map(static fn (): array => [], $shortlistedCounts);
        foreach ($statistics as $group) {
            /** @var array<string, int> $frequencies */
            $frequencies = json_decode((string) $group->frequencies, true, flags: JSON_THROW_ON_ERROR);
            foreach ($shortlistedCounts as $name => $counts) {
                if (($counts[(string) $group->item_id] ?? null) === (int) $group->documents) {
                    $complete[$name][(string) $group->item_id] = $frequencies;
                }
            }
        }

        return $complete;
    }

    /**
     * Collapse ASCII separator runs to single spaces so both terms and phrases can use
     * bytewise prefix checks. Keep ICU word boundaries and case folding for Unicode.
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
                    CAST(CONCAT(' ', REGEXP_REPLACE(LOWER($text COLLATE utf8mb4_bin), '[^a-z0-9_]+', ' ', 1, 0, 'c')) AS BINARY)
                END AS ascii_words
            ")->limit(1), 'keyword_text');
        }

        foreach ($terms as $position => $term) {
            $variants = SearchQueryData::prefixVariants($term);
            $alternatives = str_replace(' ', '[^[:alnum:]_]+', $variants);
            $prefix = self::WORD_START.(count($alternatives) === 1 ? $alternatives[0] : '(?:'.implode('|', $alternatives).')');
            $regex = 'REGEXP_LIKE('.self::SECTION_TEXT.", ?, 'i')";
            if ($usesAsciiPath) {
                $locates = implode(' OR ', array_fill(0, count($variants), 'LOCATE(CAST(? AS BINARY), keyword_text.ascii_words) > 0'));
                $ranked->selectSub("SELECT IF(keyword_text.ascii_words IS NULL, $regex, $locates)", 'term_'.$position)
                    ->addBinding([$prefix, ...array_map(static fn (string $variant): string => ' '.$variant, $variants)], 'select');
            } else {
                $ranked->selectSub("SELECT $regex", 'term_'.$position)->addBinding($prefix, 'select');
            }

            $ranked->selectSub("SELECT REGEXP_LIKE(CONCAT_WS(' ', items.title, item_sections.heading), ?, 'i')", 'topic_'.$position)
                ->addBinding($prefix, 'select');
        }

        return $ranked;
    }
}
