<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Services\SearchHitHydratorService;
use Illuminate\Support\Facades\DB;

/**
 * MySQL keyword search ranks eligible sections by how many distinct word prefixes match.
 */
final class MysqlKeywordSearchDriver implements SearchIndexContract
{
    public function __construct(
        private readonly SearchHitHydratorService $hits = new SearchHitHydratorService,
    ) {}

    public function search(
        PerimeterData $perimeter,
        string $query,
        array $allowedItemIds,
        ?string $area = null,
        int $limit = 20,
    ): array {
        unset($perimeter);

        preg_match_all('/[\p{L}\p{N}_]+/u', mb_strtolower($query), $terms);
        $prefixes = array_map(static fn (string $term): string => '(^|[^[:alnum:]_])'.$term, array_unique($terms[0]));

        if ($allowedItemIds === [] || $prefixes === []) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $score = implode(' + ', array_fill(0, count($prefixes), "REGEXP_LIKE(CONCAT_WS(' ', item_sections.heading, item_sections.body), ?, 'i')"));

        // ponytail: scan only eligible sections. Use the MySQL FULLTEXT index from #24 when it ships.
        $sections = DB::table('item_sections')
            ->whereIn('item_sections.item_id', $allowedItemIds)
            ->select(['item_sections.id as section_id', 'item_sections.item_id', 'item_sections.body'])
            ->selectRaw($score.' AS score', $prefixes)
            ->having('score', '>', 0)
            ->orderByDesc('score')
            ->orderBy('item_sections.id')
            ->limit($limit * SearchHitHydratorService::MAX_SECTIONS_PER_ITEM * 2);

        if ($area !== null && $area !== '') {
            $sections->join('items', 'items.id', '=', 'item_sections.item_id')
                ->where('items.area', $area);
        }

        $matches = $sections->get()->map(static fn (object $section): array => [
            'section_id' => (string) $section->section_id,
            'item_id' => (string) $section->item_id,
            'snippet' => mb_substr(trim((string) $section->body), 0, 160),
            'score' => (float) $section->score,
        ]);

        return $this->hits->hydrate(array_values($matches->all()), $limit);
    }
}
