<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Resolves snapshot selectors and projects historical rows through today's resource evaluator. */
final readonly class VaultSnapshotService
{
    private const int SEARCH_BATCH_SIZE = 100;

    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    public function select(PerimeterData $perimeter, ApiKey $apiKey, mixed $session, mixed $asOf): ?VaultVersion
    {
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

            $versions->whereIn('id', AgentSession::query()->active()->whereKey($session)
                ->where('api_key_id', $apiKey->id)->where('scope_type', $perimeter->scopeType->value)
                ->where('scope_id', $perimeter->scopeId)->where('started_at', '>=', AgentSession::retentionCutoff())->select('vault_version_id'));
        } elseif (is_string($asOf) && preg_match('/^instituta@v\d+$/D', $asOf) === 1) {
            $versions->where('label', $asOf);
        } else {
            $versions->where('created_at', '<=', $this->timestamp($asOf));
        }

        $snapshot = $versions->orderByDesc('sequence')->first();

        if ($snapshot === null || $snapshot->pruned_at !== null) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'Snapshot not found in your perimeter.');
        }

        return $snapshot;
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

    public function mint(PerimeterData $perimeter, ApiKey $apiKey, VaultVersion $vault): string
    {
        return AgentSession::query()->create([
            // Random UUIDs keep the handle opaque. Credential and scope are checked again on use.
            'api_key_id' => $apiKey->id,
            'scope_type' => $perimeter->scopeType,
            'scope_id' => $perimeter->scopeId,
            'vault_version_id' => $vault->id,
            'started_at' => now(),
        ])->getKey();
    }

    /** @return Builder<ItemRevision> */
    public function revisions(
        PerimeterData $perimeter,
        VaultVersion $vault,
        bool $isPublishedFallback = false,
        bool $shouldMaterializeKeys = false,
    ): Builder {
        $authorization = app(BrainPerimeterQueryService::class);
        $revisions = $authorization->restrict(ItemRevision::query(), $perimeter, shouldMaterializeKeys: $shouldMaterializeKeys)
            ->whereIn('id', $vault->getConnection()->table('vault_version_items')->where('vault_version_id', $vault->id)->select('item_revision_id'));

        if (! $isPublishedFallback) {
            // Historical pins also require access to the current item. During a draft the latest
            // publication itself supplies the current coordinates for unpinned reads.
            $currentItems = $authorization->restrict(Item::query(), $perimeter, shouldMaterializeKeys: $shouldMaterializeKeys);
            $revisions->whereIn('item_id', $currentItems->select('id'));
        }

        return app(SourceTrustService::class)->withCurrentLevel($revisions);
    }

    /**
     * MySQL authorizes the snapshot in one narrow ID query. The read transaction then
     * loads the immutable revision bodies by those IDs in bounded batches.
     *
     * @param  Builder<ItemRevision>  $revisions
     * @return Generator<int, ItemRevision>
     */
    public function revisionsForSearch(Builder $revisions): Generator
    {
        if ($revisions->getModel()->getConnection()->getDriverName() !== 'mysql') {
            yield from $revisions->lazyById(self::SEARCH_BATCH_SIZE);

            return;
        }

        $revisionIds = (clone $revisions)->select('item_revisions.id')->toBase()->cursor();
        $revisionBodies = app(SourceTrustService::class)->withCurrentLevel(ItemRevision::query());

        foreach ($revisionIds->chunk(self::SEARCH_BATCH_SIZE) as $batch) {
            yield from (clone $revisionBodies)->whereKey($batch->pluck('id')->all())->get();
        }
    }

    public function find(PerimeterData $perimeter, VaultVersion $vault, string $reference, bool $isProductLayerOnly, bool $isPublishedFallback = false): ?Item
    {
        $revisions = $this->revisions($perimeter, $vault, $isPublishedFallback);

        if ($isProductLayerOnly) {
            $revisions->where('product_id', $perimeter->scopeId);
        }

        $revision = $revisions->matchingReference($reference, $perimeter, 'item_id', $vault->sequence)->first();

        return $revision === null ? null : $this->item($revision);
    }

    public function item(ItemRevision $revision): Item
    {
        $metadata = $revision->metadata;
        $item = (new Item)->newFromBuilder([
            ...$metadata['item'],
            'revision_id' => $revision->id,
            SourceTrustService::CURRENT_LEVEL_ATTRIBUTE => $revision->getAttribute(SourceTrustService::CURRENT_LEVEL_ATTRIBUTE),
        ]);

        $item->setRelation('sections', ItemSection::hydrate($metadata['sections']));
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
