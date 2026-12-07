<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Services\SearchHitHydratorService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * MySQL keyword search ranks eligible sections by how many distinct word prefixes match.
 */
final class MysqlKeywordSearchDriver implements SearchIndexContract
{
    private const int SNIPPET_LENGTH = 160;

    /** Match PHP trim before MySQL cuts the snippet to its character limit. */
    private const string TRIM_WHITESPACE = '^[\\x{0000}\\x{0009}\\x{000A}\\x{000B}\\x{000D}\\x{0020}]+|[\\x{0000}\\x{0009}\\x{000A}\\x{000B}\\x{000D}\\x{0020}]+\\z';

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
        preg_match_all('/[\p{L}\p{N}_]+/u', mb_strtolower($query), $terms);
        $prefixes = array_map(static fn (string $term): string => '(^|[^[:alnum:]_])'.$term, array_unique($terms[0]));

        if ($prefixes === []) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $score = implode(' + ', array_fill(0, count($prefixes), "REGEXP_LIKE(CONCAT_WS(' ', item_sections.heading, item_sections.body), ?, 'i')"));

        // ponytail: scan only eligible sections. Use the MySQL FULLTEXT index from #24 when it ships.
        $ranked = DB::table('item_sections')->useWritePdo()
            // Materialize eligible IDs once, so authorization runs per item instead of per section.
            ->joinSub((clone $allowedItems)->distinct(), 'allowed_items', 'allowed_items.id', '=', 'item_sections.item_id')
            ->select(['item_sections.id as section_id', 'item_sections.item_id'])
            ->selectRaw($score.' AS score', $prefixes)
            ->having('score', '>', 0)
            ->orderByDesc('score')
            ->orderBy('item_sections.id')
            ->limit($limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2);

        if ($area !== null && $area !== '') {
            $ranked->join('items', 'items.id', '=', 'item_sections.item_id')
                ->where('items.area', $area);
        }

        $matches = DB::query()->useWritePdo()->fromSub($ranked, 'ranked_sections')
            ->join('item_sections', 'item_sections.id', '=', 'ranked_sections.section_id')
            ->select('ranked_sections.*')
            ->selectRaw("LEFT(REGEXP_REPLACE(item_sections.body, ?, ''), ?) AS snippet", [self::TRIM_WHITESPACE, self::SNIPPET_LENGTH])
            ->orderByDesc('ranked_sections.score')->orderBy('ranked_sections.section_id')
            ->get()->map(static fn (object $section): array => [
                'section_id' => (string) $section->section_id,
                'item_id' => (string) $section->item_id,
                'snippet' => (string) $section->snippet,
                'score' => (float) $section->score,
            ]);

        return $this->hits->hydrate($perimeter, array_values($matches->all()), $limit);
    }
}
