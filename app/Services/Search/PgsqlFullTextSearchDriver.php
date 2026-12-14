<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Contracts\SearchIndexContract;
use App\Services\SearchHitHydratorService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL full-text reference driver (tsvector / GIN, language-neutral `simple` configuration, any-term prefix queries).
 * Vendor SQL stays in this class.
 */
final class PgsqlFullTextSearchDriver implements SearchIndexContract
{
    public function __construct(
        private readonly SearchHitHydratorService $hits = new SearchHitHydratorService,
    ) {}

    public function search(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        ?string $area = null,
        int $limit = 20,
    ): array {
        if (trim($query) === '') {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $allowedItemsSql = $allowedItems->toSql();

        $tsQuery = $this->toTsQuery($query);
        if ($tsQuery === '') {
            return [];
        }

        $lengthPivot = SearchQueryData::BODY_LENGTH_PIVOT;
        $bindings = [$tsQuery, $tsQuery, $tsQuery, $tsQuery, $tsQuery, ...$allowedItems->getBindings()];
        $areaSql = '';
        if ($area !== null && $area !== '') {
            $areaSql = ' AND i.area = ?';
            $bindings[] = $area;
        }
        // Fetch more than asked: several sections of one item may match (#216).
        $bindings[] = $limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2;

        /** @var list<object{section_id: string, item_id: string, snippet: string, score: float|int|string}> $rows */
        $rows = DB::selectFromWriteConnection(
            <<<SQL
            SELECT
                s.id AS section_id,
                s.item_id AS item_id,
                ts_headline(
                    'simple',
                    s.body,
                    to_tsquery('simple', ?),
                    'MaxWords=20, MinWords=5, MaxFragments=1'
                ) AS snippet,
                ts_rank(s.search_vector, to_tsquery('simple', ?)) / greatest(1.0, s.token_estimate / {$lengthPivot}.0)
                    + ts_rank(to_tsvector('simple', coalesce(s.heading, '')), to_tsquery('simple', ?))
                    + ts_rank(to_tsvector('simple', i.title), to_tsquery('simple', ?)) AS score
            FROM item_sections s
            INNER JOIN items i ON i.id = s.item_id
            WHERE s.search_vector @@ to_tsquery('simple', ?)
              AND s.item_id IN ({$allowedItemsSql})
              {$areaSql}
            ORDER BY score DESC, s.id
            LIMIT ?
            SQL,
            $bindings,
        );

        return $this->hits->hydrate($perimeter, array_map(static fn (object $row): array => [
            'section_id' => (string) $row->section_id,
            'item_id' => (string) $row->item_id,
            'snippet' => (string) $row->snippet,
            'score' => (float) $row->score,
        ], $rows), $limit);
    }

    /**
     * Any term, as a prefix (#217): `colour:* | primary:*`. Language-neutral (`simple`), so an
     * Italian or German brain matches as well as an English one; ts_rank still ranks sections that
     * match more terms first.
     */
    private function toTsQuery(string $query): string
    {
        return implode(' | ', array_map(static fn (string $term): string => "'".$term."':*", SearchQueryData::terms($query)));
    }
}
