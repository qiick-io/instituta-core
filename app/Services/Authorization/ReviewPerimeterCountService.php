<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Data\PerimeterData;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Counts authorized review rows without repeatedly expanding the product-scope view on MySQL. */
final readonly class ReviewPerimeterCountService
{
    public function __construct(
        private PerimeterScopeColumnsService $scopeColumns,
        private BrainPerimeterViewsService $views,
        private BrainResourceRegistryService $resources,
    ) {}

    /**
     * Uses the same product membership as the view, restricted to the two candidate types
     * used in the count. MySQL materializes the UNION once for all the live grant checks.
     *
     * @template ReviewModel of Model
     *
     * @param  Builder<ReviewModel>  $records
     */
    public function count(Builder $records, PerimeterData $perimeter, string $relatedRecordType): int
    {
        $query = $records->toBase();
        $connection = $records->getModel()->getConnection();

        if ($connection->getDriverName() !== 'mysql') {
            return $query->count();
        }

        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        if ($organisationId === null) {
            return 0;
        }

        $candidateTypes = [$records->getModel()->getTable(), $relatedRecordType];
        [$primaryCandidates, $relatedCandidates] = array_map(fn (string $recordType) => $connection
            ->table($this->resources->candidateTable($recordType))
            ->select(['record_key', 'record_type', 'organisation_id', 'company_id', 'product_id'])
            ->where('organisation_id', $organisationId), $candidateTypes);
        $candidates = $primaryCandidates->unionAll($relatedCandidates);
        $productScope = $this->views->productScopeSql('brain_count_candidates');

        // MySQL's semijoin rewrite can evaluate uncorrelated revision/grant combinations
        // before selecting open review rows. Keep the primary-key lookups correlated.
        $query->selectRaw("/*+ SET_VAR(optimizer_switch = 'semijoin=off') */ count(*)");
        $sql = "WITH brain_count_candidates AS ({$candidates->toSql()}), brain_perimeter_product_scope AS ({$productScope}) {$query->toSql()}";

        return (int) $connection->scalar($sql, [...$candidates->getBindings(), ...$query->getBindings()], false);
    }
}
