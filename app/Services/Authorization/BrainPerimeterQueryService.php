<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\WriteBrainGrantAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ItemRevision;
use App\Models\Proposal;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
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
        private BrainPerimeterViewsService $views,
        private SharedSourceReadService $shared,
    ) {}

    /** @template ResourceModel of Model
     * @param  Builder<ResourceModel>  $query
     * @param  list<string>|null  $recordIds
     * @return Builder<ResourceModel>
     */
    public function restrict(
        Builder $query,
        PerimeterData $perimeter,
        string $action = BrainResourceRegistryService::READ,
        bool $shouldMaterializeKeys = false,
        bool $shouldUseRecordLookup = false,
        ?array $recordIds = null,
    ): Builder {
        $table = $query->getModel()->getTable();

        // Restrict the input relation itself so caller disjunctions cannot escape it.
        $query->fromSub($this->eligible($query->getModel(), $perimeter, $action, $shouldMaterializeKeys, shouldUseRecordLookup: $shouldUseRecordLookup, recordIds: $recordIds), $table)->useWritePdo();

        return $query;
    }

    /** A notification checks one known proposal, including its current consent and history restrictions. */
    public function canReadProposal(PerimeterData $perimeter, Proposal $proposal): bool
    {
        return $this->eligible($proposal, $perimeter, BrainResourceRegistryService::READ, false, $proposal->id)->exists();
    }

    /**
     * The authorized rows of the model's table, unwrapped so another query can nest it without a derived table.
     *
     * @param  list<string>|null  $recordIds
     */
    private function eligible(
        Model $model,
        PerimeterData $perimeter,
        string $action,
        bool $shouldMaterializeKeys,
        ?string $recordId = null,
        bool $shouldUseRecordLookup = false,
        ?array $recordIds = null,
    ): QueryBuilder {
        $request = $this->request($perimeter, $action);
        $table = $model->getTable();
        $connection = $model->getConnection();
        $eligible = $connection->table(BrainPerimeterViewsService::sourceScopedTable($table))->useWritePdo();
        $candidateTable = $this->registry->find(BrainResourceRegistryService::RESOURCE)?->candidateTables[$table] ?? null;

        if ($recordId !== null) {
            $eligible->where($model->getQualifiedKeyName(), $recordId);
        }

        if ($recordIds !== null) {
            $eligible->whereIn($model->getQualifiedKeyName(), $recordIds);
        }

        if ($request === null || $candidateTable === null) {
            $eligible->whereRaw('1 = 0');
        } else {
            // These candidate views expose the row's own boundary. Give the outer
            // lookup that same equality so it can use the organisation-leading indexes.
            if (in_array($table, ['items', 'item_changes', 'item_revisions', 'item_aliases', 'proposals', 'sources', 'gap_reports', 'companies'], true)) {
                $eligible->where($table.'.organisation_id', $request->organisationId);
            }

            // Authorize the typed candidate only: never scan the multi-type UNION ALL view.
            $authorized = $this->evaluator->constraintFor($request, $table)->query();
            $isMysql = $connection->getDriverName() === 'mysql';
            $hasIndexedKey = $isMysql && in_array($table, ['items', 'item_revisions'], true);
            // Below the organisation the product memberships multiply the candidates, so prove each
            // record on its own instead of holding the memberships of every record in the organisation.
            $shouldUseRecordLookup = $hasIndexedKey && ! $shouldMaterializeKeys
                && ($shouldUseRecordLookup || $perimeter->scopeType !== ScopeTypeEnum::Organisation);

            $hasMysqlTypedScope = $isMysql && (in_array($table, ['items', 'item_revisions', 'item_aliases', 'products', 'sources'], true) || $recordId !== null);
            if ($hasMysqlTypedScope || ($recordIds !== null && in_array($connection->getDriverName(), ['mysql', 'pgsql'], true))) {
                $candidates = $connection->table($candidateTable)
                    ->select('record_key', 'record_type', 'organisation_id', 'company_id', 'product_id')
                    ->where('organisation_id', $request->organisationId);
                if ($recordId !== null) {
                    // This point probe needs product memberships for only the proposal being sent.
                    $candidates->where('record_id', $recordId);
                    $authorized->where('access_authorized.record_key', 'proposals:'.$recordId);
                }

                $productScope = $this->views->productScopeSql('brain_scoped_candidates', $shouldUseRecordLookup || $table === 'sources');
                $bounded = '';
                $bindings = [];
                if ($recordIds !== null) {
                    // Bound both the evaluator's candidates and its product memberships to this page.
                    // A nonrecursive PostgreSQL CTE can use its own name to read the underlying view.
                    $view = $isMysql ? $connection->getDatabaseName().'.'.$candidateTable : $candidateTable;
                    $typed = $connection->table($view)
                        ->where('organisation_id', $request->organisationId)->whereIn('record_id', $recordIds);
                    $bounded = "{$candidateTable} AS ({$typed->toSql()}), ";
                    $bindings = $typed->getBindings();
                }

                $authorized = $connection->query()
                    ->fromSub("WITH {$bounded}brain_scoped_candidates AS ({$candidates->toSql()}), brain_perimeter_product_scope AS ({$productScope}) {$authorized->toSql()}", 'access_authorized')
                    ->addBinding([...$bindings, ...$candidates->getBindings(), ...$authorized->getBindings()], 'from');
            }

            if ($shouldMaterializeKeys && $isMysql) {
                // Bulk ranking reuses one authorization key set.
                $authorized = $connection->query()->fromSub(
                    $authorized->select('record_key', 'boundary_key')->distinct(),
                    'access_authorized',
                );
            }

            $authorized->selectRaw('1');
            $isReviewProof = $isMysql && $recordId === null && $recordIds === null && in_array($table, ['gap_reports', 'proposals'], true);
            if ($isReviewProof) {
                $authorized = $this->reviewRecordProof($authorized, $candidateTable, $model->getQualifiedKeyName());
            } elseif ($hasIndexedKey) {
                // The indexed key identifies this row in the same typed relation without a second candidate scan.
                $authorized->whereColumn('access_authorized.record_key', $table.'.perimeter_record_key')
                    ->whereColumn('access_authorized.boundary_key', $table.'.organisation_id');
            } else {
                // A single EXISTS keeps nested proposal checks within the SQLite 3.45 parser stack.
                $authorized->join("{$candidateTable} as brain_records", fn (JoinClause $join): JoinClause => $join
                    ->on('brain_records.record_key', '=', 'access_authorized.record_key')
                    ->on('brain_records.organisation_id', '=', 'access_authorized.boundary_key'))
                    ->whereColumn('brain_records.record_id', $model->getQualifiedKeyName());
            }

            $shared = $this->shared->itemKeys($perimeter, $request, $table, $candidateTable, $recordIds);
            $rows = $shared === null ? $eligible : $eligible->forNestedWhere();
            if ($shouldUseRecordLookup || $isReviewProof) {
                $this->whereRecordProof($rows, $authorized, $model, $request->scope);
            } else {
                $rows->whereExists($authorized);
            }

            if ($shared !== null) {
                $eligible->addNestedWhereQuery($rows->orWhereIn($model->getQualifiedKeyName(), $shared));
            }

            $this->restrictPersonalData($eligible, $table, $perimeter, $action);
        }

        return $eligible;
    }

    /** Bind the typed evaluator to one review row's primary key before comparing its computed record key. */
    private function reviewRecordProof(QueryBuilder $authorized, string $candidateTable, string $qualifiedKeyName): QueryBuilder
    {
        $connection = $authorized->getConnection();
        // The CTE shadows the typed view inside the evaluator. Its own definition reads the real view.
        $candidate = $connection->table($candidateTable.' as review_candidate')
            ->whereColumn('review_candidate.record_id', $qualifiedKeyName);
        $productScope = $this->views->productScopeSql($candidateTable, shouldUseRecordLookup: true);

        return $authorized->newQuery()
            ->fromSub("WITH {$candidateTable} AS ({$candidate->toSql()}), brain_perimeter_product_scope AS ({$productScope}) {$authorized->toSql()}", 'review_record_proof')
            ->addBinding($authorized->getBindings(), 'from')
            ->selectRaw('1');
    }

    private function whereRecordProof(QueryBuilder $rows, QueryBuilder $authorized, Model $model, ResourceScopeData $scope): void
    {
        // A scalar proof keeps MySQL from pulling the grant joins into a multiplying semijoin.
        $proof = '('.$authorized->limit(1)->toSql().')';
        $bindings = $authorized->getBindings();

        // Check the effective scope after source moves before running the full proof.
        // A different direct product cannot be inherited. Parent rows still need the evaluator.
        if ($scope->kind === 'product-exact') {
            $product = $rows->getGrammar()->wrap($model->qualifyColumn('product_id'));
            $proof = "CASE WHEN {$product} IS NULL OR {$product} = ? THEN {$proof} END";
            array_unshift($bindings, $scope->publicId);
        }

        $rows->whereRaw(new readonly class($proof) implements Expression
        {
            public function __construct(private string $proof) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->proof.' = 1';
            }
        }, $bindings);
    }

    /** Match the current approval on live and historical records before returning any content. */
    private function restrictPersonalData(QueryBuilder $eligible, string $table, PerimeterData $perimeter, string $action): void
    {
        if ($table === 'item_revisions') {
            $eligible->whereNull('item_revisions.withdrawn_at');
        }

        $canReadPersonalData = $perimeter->canReadPersonalData();
        $requiresCurrentConsent = $action !== BrainResourceRegistryService::EXPORT;

        if (in_array($table, ['items', 'item_changes', 'item_revisions', 'item_aliases'], true)) {
            $this->applyPersonalDataConsent($eligible, $table, $canReadPersonalData, $requiresCurrentConsent);
        }

        if ($table === 'proposals') {
            // Proposals can point at protected content even after the live item was removed.
            $blockedItem = $eligible->getConnection()->table('items')->selectRaw('1')
                ->whereColumn('items.source_id', 'proposals.source_id')->whereColumn('items.path', 'proposals.path')
                ->whereNotNull('items.personal_data_consent_id');
            $blockedRevision = $eligible->getConnection()->table('item_revisions as base_revision')->selectRaw('1')
                ->whereColumn('base_revision.id', 'proposals.item_revision_id')
                ->whereNotNull('base_revision.personal_data_consent_id');

            if ($canReadPersonalData) {
                $blockedItem->whereNotExists($this->activePersonalDataConsent($eligible, 'items'));
                $revision = new ItemRevision;
                $isMysql = $revision->getConnection()->getDriverName() === 'mysql';
                $allowedRevisionIds = $this->eligible($revision, $perimeter, $action, ! $isMysql, shouldUseRecordLookup: true)
                    ->select('item_revisions.id');

                if (! $requiresCurrentConsent) {
                    $allowedRevisionIds->whereExists($this->activePersonalDataConsent($eligible, 'item_revisions'));
                }

                if ($isMysql) {
                    // Prove only the proposal's own revision instead of materializing every readable one.
                    $blockedRevision->whereNotExists($allowedRevisionIds->whereColumn('item_revisions.id', 'base_revision.id'));
                } else {
                    // A flat NOT IN over the revision perimeter, not a derived table inside NOT EXISTS:
                    // this nests a second perimeter, and SQLite before 3.46 has a fixed parser stack.
                    $blockedRevision->whereNotIn('base_revision.id', $allowedRevisionIds);
                }
            }

            $eligible->whereNotExists($blockedItem)->whereNotExists($blockedRevision);
        }
    }

    private function applyPersonalDataConsent(QueryBuilder $eligible, string $table, bool $canReadPersonalData, bool $requiresCurrentConsent): void
    {
        if (! $canReadPersonalData) {
            $eligible->whereNull($table.'.personal_data_consent_id');
        } elseif ($requiresCurrentConsent) {
            $eligible->where(fn (QueryBuilder $query) => $query->whereNull($table.'.personal_data_consent_id')
                ->orWhereExists($this->activePersonalDataConsent($eligible, $table)));
        }
    }

    private function activePersonalDataConsent(QueryBuilder $eligible, string $table): QueryBuilder
    {
        $sources = $eligible->getConnection()->table('sources')->selectRaw('1')
            ->whereColumn('sources.personal_data_consent_id', $table.'.personal_data_consent_id');

        return $sources->whereColumn('sources.id', $table.'.source_id');
    }

    public function request(PerimeterData $perimeter, string $action): ?PerimeterRequestData
    {
        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        if ($organisationId === null) {
            return null;
        }

        $scopeKind = $perimeter->scopeType === ScopeTypeEnum::Product && BrainResourceRegistryService::isWriteAction($action)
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
        $type = $this->scopeCandidateType($perimeter->scopeType);

        return $this->unrestrictedScopes($perimeter, $action, $type)
            ?->where('record_key', 'scope-'.$this->scopeRecordKey($perimeter))->exists() ?? false;
    }

    /** @return array<string, true> */
    public function unrestrictedScopeKeys(PerimeterData $perimeter, string $action): array
    {
        $keys = [];
        foreach (ScopeTypeEnum::cases() as $type) {
            $candidate = $this->scopeCandidateType($type);
            $records = $this->unrestrictedScopes($perimeter, $action, $candidate)?->pluck('record_key') ?? [];
            foreach ($records as $record) {
                $keys[$record] = true;
            }
        }

        return $keys;
    }

    private function scopeCandidateType(ScopeTypeEnum $type): string
    {
        return match ($type) {
            ScopeTypeEnum::Organisation => 'scope-organisations',
            ScopeTypeEnum::Company => 'scope-companies',
            ScopeTypeEnum::Product => 'scope-products',
        };
    }

    private function unrestrictedScopes(PerimeterData $perimeter, string $action, string $candidate): ?QueryBuilder
    {
        $request = $this->request($perimeter, $action);

        if ($request === null) {
            return null;
        }

        $authorized = $this->evaluator->constraintFor($request, $candidate)->query()->useWritePdo();

        if (DB::connection()->getDriverName() !== 'mysql') {
            return $authorized;
        }

        // The shared view lists the product membership of every record in the brain. A scope check
        // reads a handful of scope rows, so give the evaluator the membership of those alone.
        $productScope = $this->views->productScopeSql($this->resources->candidateTable($candidate));

        return DB::query()->useWritePdo()
            ->fromSub("WITH brain_perimeter_product_scope AS ({$productScope}) {$authorized->toSql()}", 'authorized_scopes')
            ->addBinding($authorized->getBindings(), 'from');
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
        $candidate = DB::table($locationTable)->where('record_id', $perimeter->scopeId)
            ->select(['record_key', 'organisation_id', 'company_id', 'product_id'])
            ->selectRaw('? as area, ? as path, ? as visibility', [$area, $path, $visibility->value]);

        if ($sourceId !== null) {
            [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
            $sourceCandidate = $this->resources->candidateTable('sources');
            $candidate->whereExists(fn ($records) => $records->from("{$sourceCandidate} as source_records")
                ->where('source_records.record_id', $sourceId)->where('source_records.organisation_id', $organisationId)
                ->where('source_records.company_id', $companyId)->where('source_records.product_id', $productId));
        }

        // A prospective row carries the key of its organisation, company or product. Of those only a
        // product belongs to a product, so its own candidate view proves the membership. The shared
        // relation would expand every record and revision of the brain for this one row.
        $evaluator = app()->makeWith(PerimeterEvaluatorService::class, [
            'registry' => $this->resources->registry($this->resources->candidateTable('products')),
        ]);

        return $evaluator->allowsProspective($request, $candidate);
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
