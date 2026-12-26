<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Data\QueryEmbeddingData;
use App\Models\Item;
use App\Models\ItemSection;

/**
 * One search that finds a section by its words or by its meaning (#217). Keyword hits come from
 * the search driver; when embeddings are on, semantic hits from {@see BrainEmbeddingService}; the
 * two rankings are merged with reciprocal rank fusion (k = 60), which needs no score calibration
 * between lexical relevance and cosine similarity.
 *
 * @phpstan-import-type SearchHit from SearchIndexContract
 */
final class HybridSearchService
{
    public const string MODE_HYBRID = 'hybrid';

    public const string MODE_KEYWORD = 'keyword';

    public const string MODE_SEMANTIC = 'semantic';

    private const int RRF_K = 60;

    public function __construct(
        private readonly BrainEmbeddingService $embeddings,
        private readonly SearchHitHydratorService $hydrator = new SearchHitHydratorService,
    ) {}

    public static function isSemanticAvailable(): bool
    {
        return (bool) config('ai.embeddings.enabled');
    }

    /**
     * Semantic hits as contract hits (snippet from the section body), inside the allowed items.
     *
     * @param  list<string>  $allowedItemIds
     * @return list<SearchHit>
     */
    public function semanticHits(PerimeterData $perimeter, ?QueryEmbeddingData $embedding, array $allowedItemIds, int $limit, ?ProductPolicyRankingData $policyRanking = null): array
    {
        if ($embedding === null || ! self::isSemanticAvailable()) {
            return [];
        }

        $results = $this->embeddings->similarTo($perimeter, $embedding, $limit * 2, $allowedItemIds);

        if ($results === []) {
            return [];
        }

        $sections = ItemSection::query()->useWritePdo()
            ->whereIn('item_id', Item::query()->withinPerimeter($perimeter)->select('id'))
            ->whereIn('id', array_column($results, 'section_id'))
            ->get(['id', 'item_id', 'body'])
            ->keyBy('id');

        $matches = [];
        foreach ($results as $row) {
            /** @var ItemSection|null $section */
            $section = $sections->get($row['section_id']);

            if ($section === null) {
                continue;
            }

            $matches[] = [
                'section_id' => (string) $row['section_id'],
                'item_id' => (string) $row['item_id'],
                'snippet' => mb_substr(trim((string) $section->body), 0, 160),
                'score' => (float) $row['score'],
            ];
        }

        return $this->hydrator->hydrate($perimeter, $matches, $limit, $policyRanking);
    }

    /**
     * Reciprocal rank fusion of two best-first hit lists, keyed by item + section; each hit says
     * whether it matched by `keyword`, `semantic` or `both`.
     *
     * @param  list<SearchHit>  $keywordHits
     * @param  list<SearchHit>  $semanticHits
     * @return list<SearchHit>
     */
    public function fuse(array $keywordHits, array $semanticHits, int $limit): array
    {
        $fused = [];

        foreach (['keyword' => $keywordHits, 'semantic' => $semanticHits] as $source => $hits) {
            $bestScore = max([0.0, ...array_column($hits, 'score')]);
            foreach ($hits as $rank => $hit) {
                $key = $hit['id'].'#'.$hit['anchor'];
                $contribution = 1 / (self::RRF_K + $rank + 1);
                // Preserve query relevance for context cutoffs. Fusion scores encode rank alone.
                $relevance = $bestScore > 0.0 ? max(0.0, $hit['score']) / $bestScore : 0.0;

                if (isset($fused[$key])) {
                    $fused[$key]['score'] += $contribution;
                    $fused[$key]['_relevance'] = max($fused[$key]['_relevance'], $relevance);
                    $fused[$key]['match'] = 'both';
                    unset($fused[$key]['_has_keyword_coverage']);

                    continue;
                }

                $fused[$key] = [...$hit, 'score' => $contribution, '_relevance' => $relevance, 'match' => $source];
            }
        }

        return $this->hydrator->bestHits(array_values($fused), $limit);
    }
}
