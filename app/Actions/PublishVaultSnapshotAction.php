<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Serializes publication and records immutable item membership alongside the live index. */
final class PublishVaultSnapshotAction
{
    /**
     * The version that native publications of the current batch share, with the items it already changed.
     *
     * @var array{vault: VaultVersion, items: array<string, true>}|null
     */
    private static ?array $batchVersion = null;

    private static bool $isBatching = false;

    /**
     * Native publications inside the callback share one new version when they run in the same transaction. Each
     * still records its own revision and change, but the organisation's memberships are copied once instead of once
     * per publication. The version becomes visible only when that transaction commits, so no reader sees it change.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $publications
     * @return TResult
     */
    public static function batch(\Closure $publications): mixed
    {
        [$wasBatching, $previous] = [self::$isBatching, self::$batchVersion];
        [self::$isBatching, self::$batchVersion] = [true, null];

        try {
            return $publications();
        } finally {
            [self::$isBatching, self::$batchVersion] = [$wasBatching, $previous];
        }
    }

    /** A native write changes one membership while retaining the organisation's other revisions. */
    public function publishNativeRevision(Source $source, ItemRevision $revision, bool $isDeleted): VaultVersion
    {
        $previous = $this->latest($source, shouldLock: true);
        $open = self::$batchVersion;
        // Only the version this transaction created and has not committed, and only once per item, so each change keeps its own alias.
        if ($open !== null && $previous?->id === $open['vault']->id && ! isset($open['items'][$revision->item_id])) {
            $previous->forceFill(['source_commits' => [...($previous->source_commits ?? []), $source->id => $revision->id]])->save();
            DB::table('vault_version_items')->where('vault_version_id', $previous->id)->where('item_id', $revision->item_id)->delete();
            $this->addMembership($previous, $revision, $isDeleted);
            $open['items'][$revision->item_id] = true;
            self::$batchVersion = $open;

            return $previous;
        }

        $sequence = ($previous->sequence ?? 0) + 1;
        $vault = VaultVersion::query()->create([
            'organisation_id' => $source->organisation_id,
            'label' => 'instituta@v'.$sequence,
            'sequence' => $sequence,
            'source_commits' => [...($previous->source_commits ?? []), $source->id => $revision->id],
        ]);
        if ($previous !== null) {
            DB::table('vault_version_items')->insertUsing(
                ['vault_version_id', 'item_id', 'item_revision_id'],
                DB::table('vault_version_items')->where('vault_version_id', $previous->id)
                    ->where('item_id', '!=', $revision->item_id)
                    ->selectRaw('? as vault_version_id, item_id, item_revision_id', [$vault->id]),
            );
        }

        $this->addMembership($vault, $revision, $isDeleted);
        if (self::$isBatching && DB::transactionLevel() > 0) {
            self::$batchVersion = ['vault' => $vault, 'items' => [$revision->item_id => true]];
            // Once committed, the version is published and immutable. A rolled-back version is no longer the latest.
            DB::afterCommit(static function () use ($vault): void {
                if (self::$batchVersion !== null && self::$batchVersion['vault']->id === $vault->id) {
                    self::$batchVersion = null;
                }
            });
        }

        return $vault;
    }

    private function addMembership(VaultVersion $vault, ItemRevision $revision, bool $isDeleted): void
    {
        if (! $isDeleted) {
            DB::table('vault_version_items')->insert([
                'vault_version_id' => $vault->id, 'item_id' => $revision->item_id, 'item_revision_id' => $revision->id,
            ]);
        }
    }

    /** The same draft retains changes from committed chunks when a sync has to be retried. */
    public function begin(Source $source, ?string $jobId): VaultVersion
    {
        Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
        $draft = VaultVersion::query()->firstOrCreate([
            'organisation_id' => $source->organisation_id,
            'label' => 'sync:'.$source->id,
        ], ['sync_source_id' => $source->id, 'source_commits' => []]);
        $draft->forceFill(['sync_run_id' => Str::uuid7()->toString(), 'sync_checkpoint' => null, 'sync_job_id' => $jobId])->save();

        return $draft;
    }

    public function latest(Source $source, bool $shouldLock = false): ?VaultVersion
    {
        $versions = VaultVersion::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
            ->whereNotNull('sequence')->orderByDesc('sequence');

        return ($shouldLock ? $versions->lockForUpdate() : $versions)->first();
    }

    /** The caller copies memberships first, then verifies their base under the publication lock. */
    public function complete(VaultVersion $vault, Source $source, string $commit, ?VaultVersion $previous, bool $shouldVerifySourceMemberships = false): bool
    {
        Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
        $latest = $this->latest($source, shouldLock: true);

        if ($latest?->id !== $previous?->id) {
            return false;
        }

        if ($shouldVerifySourceMemberships && $this->hasMissingSourceMemberships($source, $vault)) {
            throw new RuntimeException('The draft vault is missing source items. Retry the source sync.');
        }

        $sequence = ($latest->sequence ?? 0) + 1;
        VaultVersion::query()->findOrFail($vault->id)->forceFill([
            'label' => 'instituta@v'.$sequence,
            'sequence' => $sequence,
            'source_commits' => [...($latest->source_commits ?? []), $source->id => $commit],
            'sync_source_id' => null,
            'created_at' => now(),
        ])->save();

        return true;
    }

    /** Probe the membership primary key for each live item without materialising a draft copy. */
    private function hasMissingSourceMemberships(Source $source, VaultVersion $vault): bool
    {
        return DB::table('items')->where('items.source_id', $source->id)
            ->leftJoin('vault_version_items as memberships', fn (JoinClause $membership): JoinClause => $membership
                ->on('memberships.item_id', '=', 'items.id')
                ->where('memberships.vault_version_id', $vault->id))
            ->whereNull('memberships.item_id')->exists();
    }

    /**
     * Store this source's final item revisions after the graph links have been resolved.
     *
     * @param  list<string>  $itemIds
     */
    public function writeRevisions(VaultVersion $vault, array $itemIds): void
    {
        $items = Item::query()->whereIn('id', $itemIds)->with(['sections', 'structuredTables.rows', 'outboundLinks'])->get();
        $memberships = [];

        foreach ($items as $item) {
            $memberships[] = ['vault_version_id' => $vault->id, 'item_id' => $item->id, 'item_revision_id' => $this->revision($item)->id];
        }

        DB::table('vault_version_items')->upsert($memberships, ['vault_version_id', 'item_id'], ['item_revision_id']);
    }

    /** A draft may have borrowed memberships from a previous publication attempt. */
    public function borrowedMemberships(VaultVersion $vault, Source $source): Builder
    {
        return DB::table('vault_version_items as memberships')->useWritePdo()
            ->join('item_revisions', 'item_revisions.id', '=', 'memberships.item_revision_id')
            ->where('memberships.vault_version_id', $vault->id)
            ->where('item_revisions.source_id', '!=', $source->id);
    }

    /**
     * Reuse revisions from the diff's published base. The publication lock also serializes
     * history pruning. Keep each copy bounded so a large source can release the lock between batches.
     *
     * @param  list<string>  $itemIds
     */
    public function carryForwardMemberships(VaultVersion $vault, VaultVersion $previous, array $itemIds): void
    {
        Organisation::query()->lockForUpdate()->findOrFail($vault->organisation_id);

        // Fetch before inserting to avoid MySQL's temporary table for INSERT SELECT on the same table.
        $memberships = DB::table('vault_version_items')->where('vault_version_id', $previous->id)
            ->whereIn('item_id', $itemIds)->lockForUpdate()->get(['item_id', 'item_revision_id'])
            ->map(static fn (object $membership): array => [
                'vault_version_id' => $vault->id,
                'item_id' => $membership->item_id,
                'item_revision_id' => $membership->item_revision_id,
            ])->all();

        if (count($memberships) !== count($itemIds)) {
            throw new RuntimeException('The Git sync base is missing vault memberships. Retry the source sync.');
        }

        DB::table('vault_version_items')->insert($memberships);
    }

    private function revision(Item $item): ItemRevision
    {
        $metadata = [
            'item' => Arr::except($item->getAttributes(), ['created_at', 'updated_at', 'identity_hash', 'git_path', 'git_blob_sha', 'git_sidecar_sha', 'git_link_keys']),
            'sections' => $item->sections->sortBy('position')->values()->map(static fn (ItemSection $section): array => Arr::only($section->getAttributes(), ['anchor', 'heading', 'level', 'position', 'body', 'markdown', 'token_estimate', 'blocks']))->all(),
            'tables' => $item->structuredTables->sortBy('position')->values()->map(static fn (StructuredTable $table): array => [
                ...Arr::only($table->getAttributes(), ['table_key', 'columns', 'position']),
                'rows' => $table->rows->sortBy('position')->values()->map(static fn (StructuredRow $row): array => Arr::only($row->getAttributes(), ['values', 'position']))->all(),
            ])->all(),
            'links' => $item->outboundLinks->sortBy(['target', 'relation', 'to_item_id'])->values()->map(static fn (ItemLink $link): array => Arr::only($link->getAttributes(), ['from_item_id', 'to_item_id', 'target', 'relation', 'origin']))->all(),
        ];

        $revisionHash = hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR));
        $revisions = ItemRevision::query()->where('item_id', $item->id);
        while (($revision = (clone $revisions)->where('revision_hash', $revisionHash)->first()) !== null) {
            if ($revision->getRawOriginal('visibility') === $item->visibility->value) {
                return $revision;
            }

            // A previous pin was tightened. An explicit widening needs a fresh revision without reopening that pin.
            $revisionHash = hash('sha256', $revisionHash.'|'.$revision->id);
        }

        return ItemRevision::query()->createOrFirst([
            'item_id' => $item->id,
            'revision_hash' => $revisionHash,
        ], [
            ...Arr::only($item->getAttributes(), ['source_id', 'organisation_id', 'company_id', 'product_id', 'stable_key', 'path', 'area', 'visibility', 'type', 'resolution_key', 'trust_level', 'severity', 'personal_data_consent_id', 'status', 'effective_date']),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
