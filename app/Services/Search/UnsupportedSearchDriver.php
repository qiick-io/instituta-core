<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Brain\Data\PerimeterData;
use App\Contracts\SearchIndexContract;
use App\Data\ProductPolicyRankingData;
use App\Exceptions\KeywordSearchUnsupportedException;
use Illuminate\Database\Query\Builder;

/**
 * Gives callers a clear error on database connections without a keyword driver.
 */
final class UnsupportedSearchDriver implements SearchIndexContract
{
    use SearchesRulesSeparatelyTrait;

    public function search(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        ?string $area = null,
        int $limit = 20,
        ?ProductPolicyRankingData $policyRanking = null,
    ): array {
        unset($perimeter, $query, $allowedItems, $area, $limit);

        throw new KeywordSearchUnsupportedException('search driver not supported');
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
