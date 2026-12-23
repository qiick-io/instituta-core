<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use Illuminate\Database\Query\Builder;

/**
 * Ranks the rules in a search of their own, for engines that rank inside one SQL statement.
 *
 * @phpstan-import-type SearchHit from SearchIndexContract
 */
trait SearchesRulesSeparatelyTrait
{
    /** @return array{hits: list<SearchHit>, rules: list<SearchHit>} */
    private function searchSeparately(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        Builder $allowedRules,
        int $limit,
        ?ProductPolicyRankingData $policyRanking,
    ): array {
        return [
            'hits' => $this->search($perimeter, $query, $allowedItems, limit: $limit, policyRanking: $policyRanking),
            'rules' => $this->search($perimeter, $query, $allowedRules, limit: $limit, policyRanking: $policyRanking),
        ];
    }
}
