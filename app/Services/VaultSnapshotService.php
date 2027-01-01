<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Support\MarkdownStructureParser;
use App\Data\AgentLessonRecallData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\SharedSourceReadService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;

/** Resolves snapshot selectors and projects historical rows through today's resource evaluator. */
final readonly class VaultSnapshotService
{
    private const string CONTEXT_DEFAULTS_ATTRIBUTE = 'instituta.session_context_defaults';

    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    public function select(PerimeterData $perimeter, ApiKey $apiKey, mixed $session, mixed $asOf, bool $shouldLoadContextDefaults = false): ?VaultVersion
    {
        if ($shouldLoadContextDefaults) {
            request()->attributes->remove(self::CONTEXT_DEFAULTS_ATTRIBUTE);
        }
        if ($session === null && $asOf === null) {
            return null;
        }

        if ($session !== null && $asOf !== null) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Specify either session or as_of.');
        }

        $versions = $this->versions($perimeter);

        if ($session !== null) {
            if (! is_string($session) || ! Str::isUuid($session)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'session must be a server-issued UUID.');
            }

            $activeSession = AgentSession::query()->active()->whereKey($session)
                ->where('api_key_id', $apiKey->id)->where('scope_type', $perimeter->scopeType->value)
                ->where('scope_id', $perimeter->scopeId)->where('started_at', '>=', AgentSession::retentionCutoff());
            if ($shouldLoadContextDefaults) {
                $versions->joinSub($activeSession->select(['vault_version_id', 'context_product_id', 'context_activity_type']),
                    'selected_session', 'selected_session.vault_version_id', '=', 'vault_versions.id')
                    ->select('vault_versions.*', 'selected_session.context_product_id as session_product_id', 'selected_session.context_activity_type as session_activity_type');
            } else {
                $versions->whereIn('id', $activeSession->select('vault_version_id'));
            }
        } elseif (is_string($asOf) && preg_match('/^instituta@v\d+$/D', $asOf) === 1) {
            $versions->where('label', $asOf);
        } else {
            $versions->where('created_at', '<=', $this->timestamp($asOf));
        }

        $snapshot = $versions->orderByDesc('sequence')->first();

        if ($snapshot === null || $snapshot->pruned_at !== null) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, $session === null
                ? 'Snapshot not found in your perimeter.'
                : 'Session unknown for this connection. Call instituta_context again without session to start a new one.');
        }

        // MCP and REST both select here, once the session is known to belong to this key and scope.
        request()->attributes->set(ContractAuditService::SESSION_ATTRIBUTE, $session);
        if ($shouldLoadContextDefaults && is_string($session)) {
            $productId = $snapshot->getAttribute('session_product_id');
            $activity = $snapshot->getAttribute('session_activity_type');
            if ($productId === null && $activity === null) {
                // Sessions written before these defaults were stored can reuse their opening audit row.
                $opening = ContractCall::query()->useWritePdo()->where('agent_session_id', $session)->where('api_key_id', $apiKey->id)
                    ->whereIn('tool_or_endpoint', ['instituta_context', 'instituta_check'])->where('is_task_start', true)->orderBy('called_at')->orderBy('id')
                    ->first(['target_product_id', 'activity_type']);
                $productId = $opening?->target_product_id;
                $activity = $opening?->activity_type;
            }
            request()->attributes->set(self::CONTEXT_DEFAULTS_ATTRIBUTE, new AgentLessonRecallData($activity, null, $productId));
        }

        return $snapshot;
    }

    /** Defaults are available only after validating the session against this request's credential and scope. */
    public static function contextDefaults(): ?AgentLessonRecallData
    {
        $defaults = request()->attributes->get(self::CONTEXT_DEFAULTS_ATTRIBUTE);

        return $defaults instanceof AgentLessonRecallData ? $defaults : null;
    }

    public function latest(PerimeterData $perimeter): ?VaultVersion
    {
        return $this->versions($perimeter)->orderByDesc('sequence')->first();
    }

    public function hasDraft(string $organisationId): bool
    {
        return VaultVersion::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->whereNotNull('sync_source_id')->exists();
    }

    public function versionByLabel(PerimeterData $perimeter, string $label): ?VaultVersion
    {
        return $this->versions($perimeter)->where('label', $label)->first();
    }

    /**
     * Cite the publication paired with the live read. The caller supplies only already authorised items.
     *
     * @param  list<string>  $itemIds
     * @return array<string, string>
     */
    public function citationRevisions(VaultVersion $vault, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return $vault->getConnection()->table('vault_version_items')->useWritePdo()
            ->where('vault_version_id', $vault->id)->whereIn('item_id', $itemIds)->pluck('item_revision_id', 'item_id')->all();
    }

    /** A context remains usable via its snapshot label if a session cannot be stored. */
    public function mint(PerimeterData $perimeter, ApiKey $apiKey, VaultVersion $vault, ?string $contextProductId = null, ?string $contextActivity = null): ?string
    {
        try {
            return DB::transaction(fn (): string => AgentSession::query()->create([
                // Random UUIDs keep the handle opaque. Credential and scope are checked again on use.
                'api_key_id' => $apiKey->id,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'vault_version_id' => $vault->id,
                'context_product_id' => $contextProductId,
                'context_activity_type' => $contextActivity,
                'started_at' => now(),
            ])->getKey(), attempts: 3);
        } catch (PDOException|McpDatabaseTimeoutException $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  list<string>|null  $itemIds  Limits the read to these candidates.
     * @return Builder<ItemRevision>
     */
    public function revisions(
        PerimeterData $perimeter,
        VaultVersion $vault,
        bool $isPublishedFallback = false,
        bool $shouldMaterializeKeys = false,
        ?array $itemIds = null,
        bool $shouldIncludePolicyPeers = false,
    ): Builder {
        $authorization = app(BrainPerimeterQueryService::class);
        // Organisation-wide snapshot scans favor the existing set plan.
        $shouldUseRecordLookup = $perimeter->scopeType !== ScopeTypeEnum::Organisation;
        $revisionIds = null;
        if ($itemIds !== null) {
            $pins = $vault->getConnection()->table('vault_version_items')->useWritePdo()->where('vault_version_id', $vault->id);
            if ($shouldIncludePolicyPeers) {
                // Use the keys in this vault. A live edit can move a policy to a different key.
                $requestedPins = (clone $pins)->whereIn('vault_version_items.item_id', $itemIds);
                $policyKeys = (clone $requestedPins)->join('item_revisions', 'item_revisions.id', '=', 'vault_version_items.item_revision_id')
                    ->where('item_revisions.resolution_key', '<>', '')->select('item_revisions.resolution_key');
                $peerPins = $pins->join('item_revisions', 'item_revisions.id', '=', 'vault_version_items.item_revision_id')
                    ->whereIn('item_revisions.resolution_key', $policyKeys)
                    ->select('vault_version_items.item_revision_id', 'vault_version_items.item_id');

                // Keep the point probe on the vault's item index even when there are no policy keys.
                $revisionIdsByItem = $requestedPins->select('item_revision_id', 'item_id')->unionAll($peerPins)
                    ->pluck('item_revision_id', 'item_id')->all();
                $itemIds = array_map(strval(...), array_keys($revisionIdsByItem));
                $revisionIds = array_values(array_map(strval(...), $revisionIdsByItem));
            } else {
                $revisionIds = array_values(array_map(strval(...), $pins->whereIn('item_id', $itemIds)->pluck('item_revision_id')->all()));
            }
        }
        $revisions = $authorization->restrict(ItemRevision::query(), $perimeter, shouldMaterializeKeys: $shouldMaterializeKeys, shouldUseRecordLookup: $shouldUseRecordLookup, recordIds: $revisionIds);
        $revisions->whereIn('id', $this->pinnedRevisionIds($revisions, $vault, isBounded: $revisionIds !== null));

        if (! $isPublishedFallback) {
            // Historical pins also require access to the current item. During a draft the latest
            // publication itself supplies the current coordinates for unpinned reads.
            $currentItems = $authorization->restrict(Item::query(), $perimeter, shouldMaterializeKeys: $shouldMaterializeKeys, shouldUseRecordLookup: $shouldUseRecordLookup, recordIds: $itemIds);
            $revisions->whereIn('item_id', $currentItems->select('id'));
        }

        return app(SourceTrustService::class)->withCurrentLevel($revisions);
    }

    /**
     * The snapshot's revision IDs. On MySQL an unbounded read starts from them: every sync keeps the older
     * revisions, and from the organisation index MySQL would check the authorization and the metadata filters
     * of every revision the organisation ever had before keeping those of this snapshot. A read bounded to a
     * list of known revisions or items, or to one item, keeps its own plan, which starts from those IDs.
     *
     * @param  Builder<ItemRevision>  $revisions
     */
    private function pinnedRevisionIds(Builder $revisions, VaultVersion $vault, bool $isBounded): QueryBuilder
    {
        $pins = $vault->getConnection()->table('vault_version_items')->where('vault_version_id', $vault->id);
        if ($isBounded || $vault->getConnection()->getDriverName() !== 'mysql') {
            return $pins->select('item_revision_id');
        }

        // Callers choose their own columns and filters, so the hint joins the first column when the statement is
        // compiled. The two shapes the snapshot reads use are enough: any other read keeps MySQL's own plan.
        $revisions->getQuery()->beforeQuery(static function (QueryBuilder $query): void {
            foreach ($query->wheres as $where) {
                // A subquery compiles to one Expression value. Only literal IDs, as a list or one equality, bound the read.
                $isIdList = in_array($where['type'], ['In', 'InRaw'], true) && ! ($where['values'][0] ?? null) instanceof Expression;
                $isIdEquality = $where['type'] === 'Basic' && $where['operator'] === '=' && ! $where['value'] instanceof Expression;
                if (($isIdList || $isIdEquality) && $where['boolean'] === 'and'
                    && in_array($where['column'], ['id', 'item_id', 'item_revisions.id', 'item_revisions.item_id'], true)) {
                    return;
                }
            }

            $hinted = match ($query->columns[0] ?? null) {
                'item_revisions.id' => '/*+ JOIN_PREFIX(vault_version_items@vault_pin) */ `item_revisions`.`id`',
                'item_revisions.*' => '/*+ JOIN_PREFIX(vault_version_items@vault_pin) */ `item_revisions`.*',
                default => null,
            };
            if ($hinted !== null && $query->columns !== null) {
                $query->columns[0] = new Expression($hinted);
            }
        });

        return $pins->selectRaw('/*+ QB_NAME(vault_pin) */ item_revision_id');
    }

    public function find(PerimeterData $perimeter, VaultVersion $vault, string $reference, bool $isPublishedFallback = false): ?Item
    {
        $revision = app(SharedSourceReadService::class)->productLayer(
            $this->revisions($perimeter, $vault, $isPublishedFallback, itemIds: app(ItemReferenceService::class)->candidates($perimeter, $reference)),
            $perimeter, shouldIncludeParentPolicies: true,
        )->matchingReference($reference, $perimeter, 'item_id', $vault->sequence)->first();

        return $revision === null ? null : $this->item($revision);
    }

    /** Return the live item or project its stored metadata without parsing historical sections. */
    public function itemMetadata(Item|ItemRevision $record): Item
    {
        return $record instanceof Item ? $record : $this->projectItemMetadata($record, $record->metadata['item']);
    }

    /** @param array<string, mixed> $itemAttributes */
    private function projectItemMetadata(ItemRevision $record, array $itemAttributes): Item
    {
        return (new Item)->newFromBuilder([
            // Native revisions cite their revision ID and never needed a Git commit in storage.
            'commit' => null,
            ...$itemAttributes,
            ...Arr::only($record->getAttributes(), ['organisation_id', 'company_id', 'product_id']),
            'visibility' => $record->getRawOriginal('visibility'),
            'revision_id' => $record->id,
            SourceTrustService::CURRENT_LEVEL_ATTRIBUTE => $record->getAttribute(SourceTrustService::CURRENT_LEVEL_ATTRIBUTE),
        ]);
    }

    /** Search needs section text and item metadata only. */
    public function item(ItemRevision $revision, bool $shouldLoadDetails = true): Item
    {
        $metadata = $revision->metadata;
        $item = $this->projectItemMetadata($revision, $metadata['item']);
        $item->setRelation('sections', ItemSection::hydrate($this->revisionSections($revision, $item, $metadata['sections'])));
        if (! $shouldLoadDetails) {
            return $item;
        }

        $item->setRelation('outboundLinks', ItemLink::hydrate($metadata['links']));
        $item->setRelation('structuredTables', StructuredTable::hydrate(array_map(
            static fn (array $table): array => Arr::except($table, 'rows'),
            $metadata['tables'],
        ))->each(static function (StructuredTable $table, int $position) use ($metadata): void {
            /** @var list<array<string, mixed>> $rows */
            $rows = $metadata['tables'][$position]['rows'];
            $table->setRelation('rows', StructuredRow::hydrate($rows));
        }));

        return $item;
    }

    /**
     * Ranking reads stored section fields directly and leaves model hydration to the response.
     *
     * @return array{item: Item, sections: list<array<string, mixed>>}
     */
    public function searchItem(ItemRevision $revision): array
    {
        $metadata = $revision->metadata;
        $item = $this->projectItemMetadata($revision, $metadata['item']);

        return ['item' => $item, 'sections' => $this->revisionSections($revision, $item, $metadata['sections'])];
    }

    /**
     * @param  list<array<string, mixed>>  $storedSections
     * @return list<array<string, mixed>>
     */
    private function revisionSections(ItemRevision $revision, Item $item, array $storedSections): array
    {
        $nativeMarkdown = $revision->getRawOriginal('native_markdown');

        return is_string($nativeMarkdown)
            ? array_map(static function ($section): array {
                $fields = $section->toArray();
                $fields['blocks'] = json_encode($fields['blocks'], JSON_THROW_ON_ERROR);

                return $fields;
            }, app(MarkdownStructureParser::class)->parse($nativeMarkdown, $item->path)['sections'])
            : $storedSections;
    }

    /** @return Builder<VaultVersion> */
    private function versions(PerimeterData $perimeter): Builder
    {
        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        return VaultVersion::query()->useWritePdo()->where('organisation_id', $organisationId)->whereNotNull('sequence');
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) === 1
            && date_parse($value)['warning_count'] === 0) {
            try {
                return CarbonImmutable::parse($value)->utc();
            } catch (InvalidArgumentException) {
                // Return the same validation response for an invalid calendar or wire format.
            }
        }

        throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'as_of must be a vault label or an ISO 8601 timestamp.');
    }
}
