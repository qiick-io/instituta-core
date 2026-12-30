<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\WriteBrainGrantAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\ItemRevision;
use App\Models\Proposal;
use App\Services\PerimeterScopeColumnsService;
use Closure;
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
    private const int MAX_RECORD_PLAN_IDS = 500;

    public function __construct(
        private PerimeterEvaluatorService $evaluator,
        private PerimeterScopeColumnsService $scopeColumns,
        private BrainPerimeterActorResolverService $actors,
        private ResourceRegistryService $registry,
        private BrainResourceRegistryService $resources,
        private BrainPerimeterViewsService $views,
        private SharedSourceReadService $shared,
        private DerivedContentPerimeterService $derived,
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
        // PostgreSQL bounds its plan to a known list only. Without one, each notice would prove every proposal.
        $isPostgres = $proposal->getConnection()->getDriverName() === 'pgsql';

        return $this->eligible($proposal, $perimeter, BrainResourceRegistryService::READ, false, $proposal->id, recordIds: $isPostgres ? [$proposal->id] : null)->exists();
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
        bool $shouldHideDerived = true,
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
            $shouldMaterializePostgresKeys = $connection->getDriverName() === 'pgsql' && $shouldMaterializeKeys && $recordIds === null
                && in_array($table, ['items', 'item_revisions'], true);
            $hasIndexedKey = $isMysql && in_array($table, ['items', 'item_revisions'], true);
            // Below the organisation the product memberships multiply the candidates, so prove each
            // record on its own instead of holding the memberships of every record in the organisation.
            $shouldUseRecordLookup = $hasIndexedKey && ! $shouldMaterializeKeys
                && ($shouldUseRecordLookup || $perimeter->scopeType !== ScopeTypeEnum::Organisation);

            $hasMysqlTypedScope = $isMysql && (in_array($table, ['items', 'item_revisions', 'item_aliases', 'products', 'sources', 'companies'], true) || $recordId !== null);
            if ($hasMysqlTypedScope || $shouldMaterializePostgresKeys || ($recordIds !== null && in_array($connection->getDriverName(), ['mysql', 'pgsql'], true))) {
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
                if ($shouldMaterializePostgresKeys || $recordIds !== null) {
                    // Bound both the evaluator's candidates and its product memberships to this organisation or page.
                    // A nonrecursive PostgreSQL CTE can use its own name to read the underlying view.
                    $view = $isMysql ? $connection->getDatabaseName().'.'.$candidateTable : $candidateTable;
                    $typed = $connection->table($view)
                        ->where('organisation_id', $request->organisationId);
                    if ($recordIds !== null) {
                        $typed->whereIn('record_id', $recordIds);
                    }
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
                    ->on('brain_records.organisation_id', '=', 'access_authorized.boundary_key'));
                if (! $shouldMaterializePostgresKeys) {
                    $authorized->whereColumn('brain_records.record_id', $model->getQualifiedKeyName());
                }
            }

            $shared = $this->shared->itemKeys($perimeter, $request, $table, $candidateTable, $recordIds);
            $knownIds = $recordId === null ? $recordIds : [$recordId];
            // An owner's export stays complete.
            $isDerivedHidden = $shouldHideDerived && $action !== BrainResourceRegistryService::EXPORT;
            $hiddenProposals = $table === 'proposals' && $isDerivedHidden ? $this->hiddenProposals($perimeter, $request->organisationId, $knownIds) : null;
            $ownCreates = $table === 'proposals' && $action === BrainResourceRegistryService::READ ? $this->ownWaitingCreates($perimeter, $request, $candidateTable, $knownIds) : null;
            // Readable without the item's proof: shared content, or the author's own waiting text.
            $alsoReadable = $shared ?? $ownCreates;
            $rows = $alsoReadable === null ? $eligible : $eligible->forNestedWhere();
            if ($shouldUseRecordLookup || $isReviewProof) {
                $this->whereRecordProof($rows, $authorized, $model, $request->scope);
            } elseif ($shouldMaterializePostgresKeys) {
                // Prevent PostgreSQL from folding the proof into a per-item product membership lookup.
                $authorized->select('brain_records.record_id');
                $authorizedIds = $connection->query()->fromSub(
                    "WITH authorized_ids AS MATERIALIZED ({$authorized->toSql()}) SELECT record_id FROM authorized_ids",
                    'authorized_items',
                )->addBinding($authorized->getBindings(), 'from')->select('record_id');
                $rows->whereIn($model->getQualifiedKeyName(), $authorizedIds);
            } else {
                $rows->whereExists($authorized);
            }
            if ($hiddenProposals !== null) {
                $this->hideProposalsAboutHiddenItems($rows, $hiddenProposals);
            }
            // Before the alternatives: consent for the item at a path does not cover an author's own create.
            if ($table === 'proposals') {
                $this->restrictPersonalData($rows, $table, $perimeter, $action);
            }

            if ($alsoReadable !== null) {
                $eligible->addNestedWhereQuery($ownCreates === null
                    ? $rows->orWhereIn($model->getQualifiedKeyName(), $alsoReadable)
                    : $rows->orWhereExists($rows->newQuery()->selectRaw('1')->fromSub($ownCreates, 'own_creates')->whereColumn('own_creates.record_key', $model->getQualifiedKeyName())));
            }

            if ($table !== 'proposals') {
                $this->restrictPersonalData($eligible, $table, $perimeter, $action);
            }
            if ($hiddenProposals !== null) {
                $this->whereListed($eligible, 'proposals.id', $hiddenProposals['proposals'], isExcluded: true);
                if ($hiddenProposals['before'] !== null) {
                    $eligible->whereNotExists($this->olderDependency($eligible, 'proposal_id', 'proposals.id', $hiddenProposals['before']));
                }
            } elseif ($isDerivedHidden) {
                $this->hideDerivedContent($eligible, $model, $perimeter, $request->organisationId, $recordIds);
            }
        }

        return $eligible;
    }

    /**
     * The author's own waiting creates at a taken path, authorised by the live grants as if the path
     * were free. The item there would otherwise decide who reads them and hide from authors what they
     * wrote. At a free path the usual proof already gives the same answer, so only these few rows run
     * through this one and a hidden item changes no list.
     *
     * @param  list<string>|null  $proposalIds
     */
    private function ownWaitingCreates(PerimeterData $perimeter, PerimeterRequestData $request, string $candidateTable, ?array $proposalIds): ?QueryBuilder
    {
        // The PostgreSQL grammar has no index hints.
        $hasIndexHint = $proposalIds === null && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $waiting = static fn (string $authorIndex): QueryBuilder => DB::table('proposals')->useWritePdo()
            // Start from the author's rows. MySQL otherwise intersects them with indexes that span the scope.
            ->when($hasIndexHint, static fn (QueryBuilder $creates) => $creates->forceIndex($authorIndex))
            ->join('items', static fn (JoinClause $join): JoinClause => $join
                ->on('items.source_id', '=', 'proposals.source_id')->on('items.path', '=', 'proposals.path'))
            ->leftJoin('sources as native_source', static fn (JoinClause $join): JoinClause => $join
                ->on('native_source.id', '=', 'proposals.source_id')->where('native_source.provider', SourceProviderEnum::Native->value))
            ->where('proposals.organisation_id', $request->organisationId)->where('proposals.scope_type', $perimeter->scopeType)->where('proposals.scope_id', $perimeter->scopeId)
            ->where('proposals.action', ProposalActionEnum::Create)->where('proposals.status', '<>', ProposalStatusEnum::Accepted)
            // A proposal tied to a revision follows that revision's access and consent.
            ->whereNull('proposals.item_revision_id')
            ->when($proposalIds !== null, static fn (QueryBuilder $known) => $known->whereIn('proposals.id', $proposalIds ?? []))
            ->select(['proposals.id as record_key', 'proposals.organisation_id', 'proposals.company_id', 'proposals.product_id', 'proposals.path', 'proposals.area'])
            ->selectRaw("COALESCE(native_source.default_visibility, 'internal') AS visibility")
            // One table for every reference in the proof. MySQL would otherwise read the author's creates again for each.
            ->distinct();

        // A key reads what it sent. A person reads what they or their keys sent: one indexed read each, not an OR over the scope.
        $authored = $perimeter->credentialId !== null
            ? [$waiting('proposals_api_key_id_index')->where('proposals.api_key_id', $perimeter->credentialId)]
            : [
                $waiting('proposals_proposed_by_principal_id_index')->where('proposals.proposed_by_principal_id', $perimeter->principalId),
                $waiting('proposals_api_key_id_index')->join('api_keys', 'api_keys.id', '=', 'proposals.api_key_id')->join('principals', 'principals.user_id', '=', 'api_keys.created_by')
                    ->where('principals.id', $perimeter->principalId),
            ];
        // A review page builds several lists of one scope, and this probe reads all that the author opened there.
        $authored = array_values(array_filter($authored, static fn (QueryBuilder $creates): bool => $proposalIds !== null ? $creates->exists()
            : BrainAuthorizationMemoService::remember(['own-waiting-creates', $creates->toSql(), $creates->getBindings()], static fn (): bool => $creates->exists())));
        if ($authored === []) {
            return null;
        }

        $own = count($authored) === 1 ? $authored[0] : $authored[0]->union($authored[1]);
        $authorised = $this->evaluator->constraintFor($request, 'proposals')->query()->select('record_key');
        // Shadow the typed candidate, as shared sources do, so the same live grant proof runs on these rows.
        $sql = "WITH {$candidateTable} AS ({$own->toSql()}), brain_perimeter_product_scope AS (SELECT record_key, organisation_id, product_id FROM {$candidateTable} WHERE product_id IS NOT NULL) {$authorised->toSql()}";

        // Distinct keeps the proof one table, built once, where a query turns materialization off.
        return DB::query()->fromSub($sql, 'own_waiting_creates')
            ->addBinding([...$own->getBindings(), ...$authorised->getBindings()], 'from')->select('record_key')->distinct();
    }

    /**
     * What the rule on derived content hides among proposals, exact for known ones.
     *
     * @param  list<string>|null  $proposalIds
     * @return array{proposals: list<string>, targets: list<string>, items: list<string>, before: string|null}|null
     */
    private function hiddenProposals(PerimeterData $perimeter, ?string $organisationId, ?array $proposalIds): ?array
    {
        if ($organisationId === null || ! $this->hasDerivedContent($organisationId)) {
            return null;
        }

        if ($proposalIds === null) {
            $hidden = $this->hiddenInLists($perimeter, $organisationId);

            return $hidden === null ? null : [...$hidden, 'targets' => []];
        }

        $hidden = $this->derived->hiddenProposals($perimeter, $organisationId, array_map(strtolower(...), $proposalIds), $this->readable($perimeter));

        return ['proposals' => $hidden['evidence'], 'targets' => $hidden['targets'], 'items' => [], 'before' => null];
    }

    /**
     * Another proposal for a hidden item names it and can repeat its text.
     *
     * @param  array{proposals: list<string>, targets: list<string>, items: list<string>, before: string|null}  $hidden
     */
    private function hideProposalsAboutHiddenItems(QueryBuilder $rows, array $hidden): void
    {
        $this->whereListed($rows, 'proposals.id', $hidden['targets'], isExcluded: true);
        $items = static fn (): QueryBuilder => $rows->newQuery()->selectRaw('1')->from('items')
            ->whereColumn('items.source_id', 'proposals.source_id')->whereColumn('items.path', 'proposals.path');
        if ($hidden['items'] !== []) {
            $listed = $items();
            $this->whereListed($listed, 'items.id', $hidden['items']);
            $rows->whereNotExists($listed);
        }
        if ($hidden['before'] !== null) {
            $rows->whereNotExists($items()->whereExists($this->olderDependency($rows, 'derived_item_id', 'items.id', $hidden['before'])));
        }
    }

    private function hasDerivedContent(string $organisationId): bool
    {
        return BrainAuthorizationMemoService::remember(['has-derived-content', $organisationId], fn (): bool => $this->derived->existsIn($organisationId));
    }

    /** @return array{items: list<string>, proposals: list<string>, before: string|null}|null */
    private function hiddenInLists(PerimeterData $perimeter, string $organisationId): ?array
    {
        $read = $this->request($perimeter, BrainResourceRegistryService::READ);

        return $read === null ? null : BrainAuthorizationMemoService::remember(['derived-content', $perimeter, $this->actors->resolve($read)],
            fn (): array => $this->derived->hidden($perimeter, $organisationId, $this->readable($perimeter)));
    }

    /** @return Closure(Model, list<string>): list<string> */
    private function readable(PerimeterData $perimeter): Closure
    {
        return fn (Model $candidate, array $ids): array => $this->readableIds($candidate, $perimeter, array_values(array_filter($ids, is_string(...))));
    }

    /**
     * Text drafted from other items is readable only with all of them, whoever published it.
     *
     * @param  list<string>|null  $recordIds  The candidates, when the query already names them.
     */
    private function hideDerivedContent(QueryBuilder $eligible, Model $model, PerimeterData $perimeter, ?string $organisationId, ?array $recordIds): void
    {
        $table = $model->getTable();
        $itemColumn = ['items' => 'items.id', 'item_revisions' => 'item_revisions.item_id', 'item_changes' => 'item_changes.item_id', 'item_aliases' => 'item_aliases.item_id'][$table] ?? null;
        if ($organisationId === null || $itemColumn === null || ! $this->hasDerivedContent($organisationId)) {
            return;
        }

        if ($recordIds !== null) {
            // A caller's UUID can be upper case, which MySQL matches and the graph must too.
            $itemIds = $table === 'items' ? array_map(strtolower(...), $recordIds) : array_values(array_map(strval(...), $model->newQuery()->useWritePdo()
                ->whereIn($model->getQualifiedKeyName(), $recordIds)->distinct()->pluck($itemColumn)->all()));
            $this->whereListed($eligible, $itemColumn, $this->derived->hiddenItems($perimeter, $organisationId, $itemIds, $this->readable($perimeter)), isExcluded: true);

            return;
        }

        $hidden = $this->hiddenInLists($perimeter, $organisationId);
        $this->whereListed($eligible, $itemColumn, $hidden['items'] ?? [], isExcluded: true);
        if (isset($hidden['before'])) {
            $eligible->whereNotExists($this->olderDependency($eligible, 'derived_item_id', $itemColumn, $hidden['before']));
        }
    }

    /** A dependency outside the evaluated ones, looked up by its index. */
    private function olderDependency(QueryBuilder $rows, string $column, string $matches, string $before): QueryBuilder
    {
        return $rows->newQuery()->selectRaw('1')->from('evidence_dependencies as older')
            ->whereColumn('older.'.$column, $matches)->where('older.id', '<', $before);
    }

    /**
     * The records the perimeter reads before the rule on derived content.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function readableIds(Model $model, PerimeterData $perimeter, array $ids): array
    {
        // The record plan pays its setup per statement. One set plan is faster for a long list.
        $isLong = count($ids) > self::MAX_RECORD_PLAN_IDS;
        $rows = $this->eligible($model, $perimeter, BrainResourceRegistryService::READ, false, recordIds: $isLong ? null : $ids, shouldHideDerived: false);
        if ($isLong) {
            $this->whereListed($rows, $model->getQualifiedKeyName(), $ids);
        }

        return array_values(array_map(strval(...), $rows->pluck($model->getQualifiedKeyName())->all()));
    }

    /**
     * One JSON binding for any number of IDs: MySQL refuses a statement above 65,535 placeholders.
     *
     * @param  list<string>  $ids
     */
    private function whereListed(QueryBuilder $rows, string $column, array $ids, bool $isExcluded = false): void
    {
        if ($ids === []) {
            // Nothing to exclude. Callers never include an empty list.
            return;
        }

        $list = [json_encode($ids, JSON_THROW_ON_ERROR)];
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // The distinct derived table is built once and gets an index, also where a query turns materialization off.
            $rows->whereExists($rows->newQuery()->selectRaw('1')
                ->fromRaw("(SELECT DISTINCT listed_id FROM JSON_TABLE(?, '$[*]' COLUMNS (listed_id VARCHAR(36) PATH '$')) AS listed_rows) AS listed_ids", $list)
                ->whereColumn('listed_ids.listed_id', $column), not: $isExcluded);

            return;
        }

        $listed = $driver === 'pgsql'
            ? $rows->newQuery()->selectRaw('CAST(listed_id AS uuid)')->fromRaw('jsonb_array_elements_text(CAST(? AS jsonb)) AS listed_ids(listed_id)', $list)
            : $rows->newQuery()->select('value')->fromRaw('json_each(?)', $list);
        $rows->whereIn($column, $listed, not: $isExcluded);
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
                $allowedRevisionIds = $this->eligible($revision, $perimeter, $action, ! $isMysql, shouldUseRecordLookup: true, shouldHideDerived: false)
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

    /**
     * Checks proposed attributes against the registered scope: in a writer's transaction under the
     * writers' lock, and for a page or tool that only asks as a plain read.
     */
    public function allowsLocation(PerimeterData $perimeter, string $action, ?string $area, string $path, VisibilityEnum $visibility, ?string $sourceId = null): bool
    {
        $request = $this->request($perimeter, $action);

        if ($request === null) {
            return false;
        }

        $candidate = $this->scopeLocation($perimeter)
            ->select(['record_key', 'organisation_id', 'company_id', 'product_id'])
            ->selectRaw('? as area, ? as path, ? as visibility', [$area, $path, $visibility->value]);

        if ($sourceId !== null) {
            [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
            $sourceCandidate = $this->resources->candidateTable('sources');
            $candidate->whereExists(fn ($records) => $records->from("{$sourceCandidate} as source_records")
                ->where('source_records.record_id', $sourceId)->where('source_records.organisation_id', $organisationId)
                ->where('source_records.company_id', $companyId)->where('source_records.product_id', $productId));
        }

        if (DB::transactionLevel() === 0) {
            return $this->readableLocations($request, $candidate)->exists();
        }

        // A prospective row carries the key of its organisation, company or product. Of those only a
        // product belongs to a product, so its own candidate view proves the membership. The shared
        // relation would expand every record and revision of the brain for this one row.
        $evaluator = app()->makeWith(PerimeterEvaluatorService::class, [
            'registry' => $this->resources->registry($this->resources->candidateTable('products')),
        ]);

        return $evaluator->allowsProspective($request, $candidate);
    }

    /**
     * Checks every visibility at the same scope in one read proof for usage aggregates.
     * Each candidate has its own key so a grant can allow or deny each visibility independently.
     *
     * @return list<VisibilityEnum>
     */
    public function readableVisibilityLevels(PerimeterData $perimeter): array
    {
        $request = $this->request($perimeter, BrainResourceRegistryService::READ);
        if ($request === null) {
            return [];
        }

        $levels = VisibilityEnum::cases();
        $visibilityRows = implode(' UNION ALL ', array_fill(0, count($levels), 'SELECT ? AS visibility'));
        $candidates = $this->scopeLocation($perimeter)
            ->crossJoinSub($visibilityRows, 'location_levels')
            ->addBinding(array_column($levels, 'value'), 'join')
            ->select('organisation_id', 'company_id', 'product_id', 'location_levels.visibility')
            // MySQL gives a bare NULL a binary charset, which the text grant predicate cannot collate.
            ->selectRaw("location_levels.visibility as record_key, CAST(NULL AS CHAR) as area, '' as path");
        $allowed = $this->readableLocations($request, $candidates)->pluck('record_key')->all();

        return array_values(array_filter($levels, static fn (VisibilityEnum $level): bool => in_array($level->value, $allowed, true)));
    }

    private function scopeLocation(PerimeterData $perimeter): QueryBuilder
    {
        // Prospective locations reuse the scope entity rather than the restricted scope-* candidate.
        $table = $this->resources->candidateTable(match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => 'organisations',
            ScopeTypeEnum::Company => 'companies',
            ScopeTypeEnum::Product => 'products',
        });

        return DB::table($table)->where('record_id', $perimeter->scopeId);
    }

    /** Applies the live grant proof for a read that has no protected write to make. */
    private function readableLocations(PerimeterRequestData $request, QueryBuilder $candidates): QueryBuilder
    {
        // Shadow the typed candidate with the proposed rows, as the author's own waiting creates do.
        $table = $this->resources->candidateTable('proposals');
        $authorised = $this->evaluator->constraintFor($request, 'proposals')->query()->select('record_key');
        $sql = "WITH {$table} AS ({$candidates->toSql()}), brain_perimeter_product_scope AS (SELECT record_key, organisation_id, product_id FROM {$table} WHERE product_id IS NOT NULL) {$authorised->toSql()}";

        return DB::query()->useWritePdo()->fromSub($sql, 'proposed_location')
            ->addBinding([...$candidates->getBindings(), ...$authorised->getBindings()], 'from');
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
