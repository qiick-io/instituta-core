<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\WriteBrainGrantAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\ResourceRegistryService;

/** Projects the evaluator's authorized record keys into the product's actual read models. */
final readonly class BrainPerimeterQueryService
{
    public function __construct(
        private PerimeterEvaluatorService $evaluator,
        private PerimeterScopeColumnsService $scopeColumns,
        private BrainPerimeterActorResolverService $actors,
        private ResourceRegistryService $registry,
        private BrainResourceRegistryService $resources,
    ) {}

    /** @template ResourceModel of Model
     * @param  Builder<ResourceModel>  $query
     * @return Builder<ResourceModel>
     */
    public function restrict(Builder $query, PerimeterData $perimeter, string $action = BrainResourceRegistryService::READ): Builder
    {
        $request = $this->request($perimeter, $action);
        $model = $query->getModel();
        $table = $model->getTable();
        $connection = $model->getConnection();
        $eligible = $connection->table($table)->useWritePdo();
        $candidateTable = $this->registry->find(BrainResourceRegistryService::RESOURCE)?->candidateTables[$table] ?? null;

        if ($request === null || $candidateTable === null) {
            $eligible->whereRaw('1 = 0');
        } else {
            // Authorize the typed candidate only: never scan the multi-type UNION ALL view.
            $keys = $this->evaluator->constraintFor($request, $table)->query()->selectRaw('1')
                ->whereColumn('access_authorized.record_key', 'brain_records.record_key')
                ->whereColumn('access_authorized.boundary_key', 'brain_records.organisation_id');
            $records = $connection->table("{$candidateTable} as brain_records")->selectRaw('1')
                ->whereColumn('brain_records.record_id', $model->getQualifiedKeyName())
                ->whereExists($keys);
            $eligible->whereExists($records);
        }

        // Restrict the input relation itself so caller disjunctions cannot escape it.
        $query->fromSub($eligible, $table)->useWritePdo();

        return $query;
    }

    public function request(PerimeterData $perimeter, string $action): ?PerimeterRequestData
    {
        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        if ($organisationId === null) {
            return null;
        }

        $scopeKind = $perimeter->scopeType === ScopeTypeEnum::Product && $action === BrainResourceRegistryService::WRITE
            ? 'product-layer' : WriteBrainGrantAction::scopeKind($perimeter->scopeType);
        $request = new PerimeterRequestData(
            BrainResourceRegistryService::RESOURCE,
            $action,
            $organisationId,
            new ResourceScopeData($scopeKind, $perimeter->scopeId),
        );

        $this->actors->associate($request, $perimeter);

        return $request;
    }

    /** Checks whether one grant covers the whole scope, including restricted visibility. */
    public function allowsUnrestrictedScope(PerimeterData $perimeter, string $action): bool
    {
        $request = $this->request($perimeter, $action);

        if ($request === null) {
            return false;
        }

        $scopeType = match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => 'scope-organisations',
            ScopeTypeEnum::Company => 'scope-companies',
            ScopeTypeEnum::Product => 'scope-products',
        };

        return $this->evaluator->constraintFor($request, $scopeType)->query()->useWritePdo()
            ->where('record_key', 'scope-'.$this->scopeRecordKey($perimeter))->exists();
    }

    /** Checks proposed attributes in the writer's transaction against the registered scope. */
    public function allowsLocation(PerimeterData $perimeter, string $action, ?string $area, string $path, VisibilityEnum $visibility, ?string $sourceId = null): bool
    {
        $request = $this->request($perimeter, $action);

        if ($request === null) {
            return false;
        }

        // Prospective rows reuse the scope entity candidate (not the restricted scope-* rows).
        $locationTable = $this->resources->candidateTable(match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => 'organisations',
            ScopeTypeEnum::Company => 'companies',
            ScopeTypeEnum::Product => 'products',
        });
        $candidate = DB::table($locationTable)->where('record_key', $this->scopeRecordKey($perimeter))
            ->select(['record_key', 'organisation_id', 'company_id', 'product_id'])
            ->selectRaw('? as area, ? as path, ? as visibility', [$area, $path, $visibility->value]);

        if ($sourceId !== null) {
            [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
            $sourceCandidate = $this->resources->candidateTable('sources');
            $candidate->whereExists(fn ($records) => $records->from("{$sourceCandidate} as source_records")
                ->where('source_records.record_key', 'sources:'.$sourceId)->where('source_records.organisation_id', $organisationId)
                ->where('source_records.company_id', $companyId)->where('source_records.product_id', $productId));
        }

        return $this->evaluator->allowsProspective($request, $candidate);
    }

    private function scopeRecordKey(PerimeterData $perimeter): string
    {
        $table = match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => 'organisations',
            ScopeTypeEnum::Company => 'companies',
            ScopeTypeEnum::Product => 'products',
        };

        return $table.':'.$perimeter->scopeId;
    }
}
