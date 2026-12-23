<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Brain\Data\PerimeterData;
use App\Data\ProductPolicyRankingData;
use Illuminate\Database\Query\Builder;

/**
 * Full-text search behind the public contract. Perimeter is applied by the caller
 * (a query selecting eligible item IDs); drivers only rank and snippet within that set.
 *
 * @phpstan-type SearchHit array{
 *     id: string, stable_key: string, title: string, summary: string, type: string, area: string,
 *     product_id: string|null, status: string, superseded_by: string|null, authority: 'governing'|'evidence',
 *     policy_scope: string|null, overridden_for_product: bool,
 *     anchor: string, heading: string, token_estimate: int, snippet: string, trust: string, score: float,
 *     citation: array{source: string, path: string, section: string|null, commit: string|null, uri: string, revision_id?: string},
 *     _visibility: \App\Brain\Enums\VisibilityEnum, _mirror: array{mirror: string, canonical: string, is_generated: bool}, _navigation?: bool, _relevance?: float, _has_keyword_coverage?: bool, match?: string
 * }
 */
interface SearchIndexContract
{
    /** @return list<SearchHit> */
    public function search(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        ?string $area = null,
        int $limit = 20,
        ?ProductPolicyRankingData $policyRanking = null,
    ): array;

    /**
     * Search all allowed items, and the rules among them ranked only against each other. Long
     * documents on the same topic would otherwise keep a short rule out of the results.
     *
     * @return array{hits: list<SearchHit>, rules: list<SearchHit>}
     */
    public function searchWithRules(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        Builder $allowedRules,
        int $limit = 20,
        ?ProductPolicyRankingData $policyRanking = null,
    ): array;
}
