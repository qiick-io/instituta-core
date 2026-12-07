<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\PublishVaultSnapshotAction;
use App\Brain\Data\BrainRepositoryData;
use App\Brain\Data\ItemData;
use App\Brain\Data\LinkEdgeData;
use App\Brain\Data\ReadRequestData;
use App\Brain\Data\SectionData;
use App\Brain\Data\SkippedFileData;
use App\Brain\Data\StructuredTableData;
use App\Brain\Data\ValidationIssueData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Brain\Readers\BrainReader;
use App\Enums\ItemChangeKindEnum;
use App\Enums\QuotaMetricEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Exceptions\GitRemoteAuthException;
use App\Exceptions\QuotaExceededException;
use App\Jobs\EmbedItemSectionJob;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Source;
use App\Models\SourceVersion;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Notifications\SyncFailedNotification;
use App\Notifications\SyncFinishedNotification;
use Illuminate\Cache\Lock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Read-only ingest: mirror/read a source via the brain reader and upsert the index.
 * Re-sync prunes items (and cascaded sections / links / tables / search rows) that
 * the reader no longer returns for this source — deleted files or newly skipped paths.
 *
 * Scheduled and webhook syncs pass `$isForced = false`: when the source is still at the
 * indexed commit they stop after the fetch (#199). After a successful sync, materialised
 * proposals whose change is now in the source are marked merged.
 *
 * @phpstan-import-type SourcePathState from SourcePathService
 */
final class SourceSyncService
{
    private const int LOCK_SECONDS = 900;

    /** @var list<string> Sections created or changed by the running sync, embedded once it commits (#226). */
    private array $sectionsToEmbed = [];

    public function __construct(
        private readonly DenylistGuardService $denylist = new DenylistGuardService,
        private readonly BrainReader $reader = new BrainReader,
        private readonly QuotaEnforcementService $quotas = new QuotaEnforcementService,
        private readonly SearchIndexWriterService $searchIndex = new SearchIndexWriterService,
        private readonly MergedProposalDetectorService $mergedProposals = new MergedProposalDetectorService,
        private readonly BrainAssetStorageService $assets = new BrainAssetStorageService,
        private readonly PublishVaultSnapshotAction $snapshots = new PublishVaultSnapshotAction,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function sync(Source $source, bool $isForced = true, ?string $lockOwner = null): array
    {
        // Inline syncs and queued jobs share the mirror and must publish in preparation order.
        return Cache::lock($this->lockName($source->id), self::LOCK_SECONDS, $lockOwner)
            ->get(fn (): array => $this->syncLocked($source->refresh(), $isForced)) ?: [
                'reason' => 'sync_in_progress',
                'message' => 'This source already has a sync in progress.',
                'items_upserted' => 0,
                'sections_upserted' => 0,
                'links_upserted' => 0,
                'skipped' => [],
                'issues' => [],
                'versions_upserted' => 0,
            ];
    }

    /**
     * Settle only the sync that the failed queue attempt owned. Leave the lease in place
     * because a timed-out worker may still have a Git child writing the scratch mirror.
     */
    public function recordInterruptedSync(string $sourceId, string $lockOwner): void
    {
        $lock = Cache::restoreLock($this->lockName($sourceId), $lockOwner);

        if (! $lock instanceof Lock || ! $lock->isOwnedByCurrentProcess()) {
            return;
        }

        $source = Source::query()->useWritePdo()->where('sync_status', SyncStatusEnum::Syncing)->find($sourceId);

        if ($source !== null) {
            $this->fail($source, [
                'reason' => 'sync_failed',
                'message' => 'The sync worker stopped before this source finished syncing.',
                'items_upserted' => 0,
                'sections_upserted' => 0,
                'links_upserted' => 0,
                'skipped' => [],
                'issues' => [],
                'versions_upserted' => 0,
            ]);
        }
    }

    private function lockName(string $sourceId): string
    {
        return 'instituta.source-sync:'.$sourceId;
    }

    /** @return array<string, mixed> */
    private function syncLocked(Source $source, bool $isForced): array
    {
        $statusBeforeSync = $source->sync_status;
        $this->sectionsToEmbed = [];
        $snapshot = null;

        try {
            $source->forceFill([
                'sync_status' => SyncStatusEnum::Syncing,
            ])->save();

            $this->denylist->assertAllowed($source->name, $source->remote_url, $source->local_path);

            $workspace = $this->prepareWorkspace($source);
            [$readRoot, $commit, $versions] = $workspace;

            if (! $isForced && $this->isUnchanged($source, $commit, $statusBeforeSync)) {
                return $this->skipUnchanged($source, $commit);
            }

            try {
                $this->quotas->consume(
                    organisationId: $source->organisation_id,
                    metric: QuotaMetricEnum::SourceSyncs,
                    companyId: $source->company_id,
                );
            } catch (QuotaExceededException $exception) {
                return $this->fail($source, [
                    'reason' => 'quota_exceeded',
                    'message' => $exception->getMessage(),
                    'items_upserted' => 0,
                    'sections_upserted' => 0,
                    'links_upserted' => 0,
                    'skipped' => [],
                    'issues' => [],
                    'versions_upserted' => 0,
                ]);
            }

            $paths = app(SourcePathService::class);
            if (isset($workspace[3])) {
                $snapshotPath = storage_path('app/instituta/snapshots/'.Str::uuid7());
                $paths->copyLocalTree($readRoot, $snapshotPath, $workspace[3], shouldIncludeGit: false);
                $snapshot = $snapshotPath;
            } else {
                $paths->assertNoSymlinks($readRoot);
            }

            $repo = $this->reader->read(new ReadRequestData(
                path: $snapshot ?? $readRoot,
                source: $source->name,
                commit: $commit,
                denylist: $this->denylist->tokens(),
                allowsPersonalData: $source->personal_data_consent_id !== null,
            ));

            foreach ($repo->items as $item) {
                if ($item->adapter === 'asset' && ! $item->hasPersonalData) {
                    $this->assets->store($source->organisation_id, rtrim($repo->path, '/').'/'.$item->path, $this->assetHash($item));
                }
            }

            $report = DB::transaction(function () use ($source, $repo, $commit, $versions, $readRoot, $snapshot): array {
                $this->sectionsToEmbed = [];
                $source = clone $source;
                $vault = $this->snapshots->begin($source, $commit);
                $current = Source::query()->lockForUpdate()->findOrFail($source->id);
                if (Arr::only($source->getAttributes(), Source::LOCATION_FIELDS) !== Arr::only($current->getAttributes(), Source::LOCATION_FIELDS)) {
                    throw new RuntimeException('Source location changed while preparing the sync.');
                }

                if ($source->personal_data_consent_id !== $current->personal_data_consent_id) {
                    throw new RuntimeException('Source personal data approval changed while preparing the sync.');
                }

                foreach ($repo->items as $item) {
                    if ($item->adapter === 'asset' && $item->hasPersonalData) {
                        $this->assets->store($source->organisation_id, rtrim($repo->path, '/').'/'.$item->path, $this->assetHash($item), $source->id);
                    }
                }

                $declared = $repo->manifest->trustLevel ?? TrustLevelEnum::Untrusted;
                $source = $current;
                $source->trust_level = $declared->cappedBy($source->maximum_trust_level);
                $counts = $this->upsertIndex($source, $repo, $commit, $vault);
                $versionCount = $this->upsertVersions($source, $versions, $commit);
                $this->snapshots->complete($vault, $source);
                $this->mergedProposals->markMergedIn($source, $vault);

                $report = [
                    'items_upserted' => $counts['items'],
                    'sections_upserted' => $counts['sections'],
                    'links_upserted' => $counts['links'],
                    'skipped' => array_map(
                        static fn (SkippedFileData $skip): array => $skip->toArray(),
                        $repo->skipped,
                    ),
                    'issues' => array_map(
                        static fn (ValidationIssueData $issue): array => $issue->toArray(),
                        $repo->issues,
                    ),
                    'versions_upserted' => $versionCount,
                    'commit' => $commit,
                    'read_path' => $snapshot === null ? $repo->path : $readRoot,
                    Source::DECLARED_TRUST_REPORT_KEY => $declared->value,
                ];

                $source->forceFill([
                    'last_synced_commit' => $commit,
                    'sync_status' => SyncStatusEnum::Ok,
                    'last_synced_at' => now(),
                    'last_sync_report' => $report,
                ])->save();

                return $report;
            }, attempts: 3);

            $source->refresh();
            $this->queueEmbeddings();

            activity('sync')
                ->performedOn($source)
                ->event('source.synced')
                ->withProperties([
                    'organisation_id' => $source->organisation_id,
                    'status' => SyncStatusEnum::Ok->value,
                    'commit' => $commit,
                    'items_upserted' => $report['items_upserted'],
                    'sections_upserted' => $report['sections_upserted'],
                ])
                ->log('source.synced');

            if ($report['skipped'] !== []) {
                app(ActivityEventLoggerService::class)->scannerSkips($source, $report['skipped']);
            }

            app(NotifyOrganisationUsersService::class)->notify(
                $source->organisation_id,
                new SyncFinishedNotification(
                    source: $source,
                    itemsUpserted: (int) $report['items_upserted'],
                ),
            );

            return $report;
        } catch (DenylistHitException $exception) {
            return $this->fail($source, [
                'reason' => 'denylist_hit',
                'message' => $exception->getMessage(),
                'matched_token' => $exception->matchedToken,
                'items_upserted' => 0,
                'sections_upserted' => 0,
                'links_upserted' => 0,
                'skipped' => [],
                'issues' => [],
                'versions_upserted' => 0,
            ]);
        } catch (GitRemoteAuthException $exception) {
            return $this->fail($source, [
                'reason' => 'auth_required',
                'auth_failure' => $exception->failure->value,
                'message' => $exception->getMessage(),
                'host' => $source->remote_url !== null
                    ? (parse_url($source->remote_url, PHP_URL_HOST) ?: null)
                    : null,
                'items_upserted' => 0,
                'sections_upserted' => 0,
                'links_upserted' => 0,
                'skipped' => [],
                'issues' => [],
                'versions_upserted' => 0,
            ]);
        } catch (Throwable $exception) {
            return $this->fail($source, [
                'reason' => 'sync_failed',
                'message' => $exception->getMessage(),
                'items_upserted' => 0,
                'sections_upserted' => 0,
                'links_upserted' => 0,
                'skipped' => [],
                'issues' => [],
                'versions_upserted' => 0,
            ]);
        } finally {
            if ($snapshot !== null) {
                File::deleteDirectory($snapshot);
            }
        }
    }

    /**
     * Queues an embedding for every section the sync created or changed (#226), so hybrid search
     * never runs on stale vectors. Nothing while embeddings are off; `instituta:embed` stays for
     * a full backfill (first enable, model change).
     *
     * @side-effect Dispatches EmbedItemSectionJob per section.
     */
    private function queueEmbeddings(): void
    {
        if (! (bool) config('ai.embeddings.enabled')) {
            return;
        }

        foreach (array_unique($this->sectionsToEmbed) as $sectionId) {
            EmbedItemSectionJob::dispatch($sectionId);
        }

        $this->sectionsToEmbed = [];
    }

    /**
     * A scheduled or webhook sync has nothing to do when the source is still at the commit
     * the index was built from. Only real git commits count: a plain folder reports `HEAD`
     * and is always re-read.
     */
    private function isUnchanged(Source $source, string $commit, SyncStatusEnum $statusBeforeSync): bool
    {
        return $statusBeforeSync === SyncStatusEnum::Ok
            && $source->declaredTrustLevel() !== null
            && preg_match('/\A[0-9a-f]{40}\z/', $commit) === 1
            && $source->last_synced_commit === $commit;
    }

    /**
     * Records the check without rebuilding the index or spending the tenant's sync quota.
     *
     * @return array<string, mixed>
     */
    private function skipUnchanged(Source $source, string $commit): array
    {
        $source->forceFill([
            'sync_status' => SyncStatusEnum::Ok,
            'last_synced_at' => now(),
        ])->save();

        return ['skipped_unchanged' => true, 'commit' => $commit, 'items_upserted' => 0];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function fail(Source $source, array $report): array
    {
        $report = DB::transaction(function () use ($source, $report): array {
            $current = Source::query()->lockForUpdate()->find($source->id);

            if ($current === null) {
                return $report;
            }

            // Keep the last known declaration unless a repository location change cleared it.
            $declared = $current->declaredTrustLevel();

            if ($declared !== null) {
                $report[Source::DECLARED_TRUST_REPORT_KEY] = $declared->value;
            }

            $current->forceFill([
                'sync_status' => SyncStatusEnum::Failed,
                'last_synced_at' => now(),
                'last_sync_report' => $report,
            ])->save();
            $source->setRawAttributes($current->getAttributes(), sync: true);

            return $report;
        }, attempts: 3);

        activity('sync')
            ->performedOn($source)
            ->event('source.sync_failed')
            ->withProperties([
                'organisation_id' => $source->organisation_id,
                'status' => SyncStatusEnum::Failed->value,
                'reason' => $report['reason'] ?? null,
                'message' => $report['message'] ?? null,
            ])
            ->log('source.sync_failed');

        app(NotifyOrganisationUsersService::class)->notify(
            $source->organisation_id,
            new SyncFailedNotification(
                source: $source,
                reason: (string) ($report['reason'] ?? 'sync_failed'),
            ),
        );

        return $report;
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, 3?: SourcePathState}
     */
    private function prepareWorkspace(Source $source): array
    {
        return match ($source->provider) {
            SourceProviderEnum::Local => $this->prepareLocal($source),
            SourceProviderEnum::Git, SourceProviderEnum::Github => $this->prepareGitMirror($source),
        };
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, 3: SourcePathState}
     */
    private function prepareLocal(Source $source): array
    {
        $paths = app(SourcePathService::class);
        $root = $paths->root($source->local_path, shouldRequireCanonical: true);
        $rootState = $paths->directoryState($root);
        $content = $paths->subdirectory($root, $source->path);
        $contentState = $paths->directoryState($content);
        $this->denylist->assertAllowed($source->name, null, $content);

        $commit = $this->resolveLocalCommit($root);
        $versions = [['label' => 'HEAD', 'commit' => $commit]];

        if ($paths->directoryState($root) !== $rootState) {
            throw new RuntimeException('Local source changed while it was being read.');
        }

        return [$content, $commit, $versions, $contentState];
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>}
     */
    private function prepareGitMirror(Source $source): array
    {
        [$mirror, $commit, $versions] = app(GitSourceSyncService::class)->prepare($source);

        return [app(SourcePathService::class)->subdirectory($mirror, $source->path), $commit, $versions];
    }

    private function resolveLocalCommit(string $root): string
    {
        if (! is_dir($root.DIRECTORY_SEPARATOR.'.git')) {
            return 'HEAD';
        }

        $rev = Process::path($root)->run(['git', 'rev-parse', 'HEAD']);
        if ($rev->failed()) {
            return 'HEAD';
        }

        $commit = trim($rev->output());

        return $commit !== '' ? $commit : 'HEAD';
    }

    /**
     * @param  list<array{label: string, commit: string}>  $versions
     */
    private function upsertVersions(Source $source, array $versions, string $fallbackCommit): int
    {
        $count = 0;
        if ($versions === []) {
            $versions = [['label' => 'HEAD', 'commit' => $fallbackCommit]];
        }

        foreach ($versions as $version) {
            SourceVersion::query()->updateOrCreate(
                [
                    'source_id' => $source->id,
                    'label' => $version['label'],
                ],
                [
                    'commit' => $version['commit'],
                ],
            );
            $count++;
        }

        return $count;
    }

    /**
     * @return array{items: int, sections: int, links: int}
     */
    private function upsertIndex(Source $source, BrainRepositoryData $repo, string $commit, VaultVersion $vault): array
    {
        $items = 0;
        $sections = 0;
        $pathToItemId = [];
        $pathsByKey = [];
        $identities = $this->identities($source, $repo);

        foreach ($identities as $path => $identity) {
            if (isset($pathsByKey[$identity['key']])) {
                throw new RuntimeException('Each item in a source must have a unique stable_key.');
            }

            $pathsByKey[$identity['key']] = $path;
        }

        $this->pruneStaleItems($source, array_keys($pathsByKey), $vault);
        $previousPaths = $this->vacateMovedPaths($source, $pathsByKey, $vault);

        foreach ($repo->items as $itemData) {
            $identity = $identities[$itemData->path];
            $item = $this->upsertItem($source, $itemData, $commit, $identity['key'], $identity['hash']);

            // MySQL/MariaDB JSON columns often report frontmatter dirty after a no-op
            // round-trip; compare the decoded value so unchanged items stay quiet.
            $isItemChanged = $item->wasChanged(['content_hash', 'title', 'summary', 'area', 'visibility', 'status', 'superseded_by', 'trust_level', 'personal_data_consent_id'])
                || ($item->wasChanged('frontmatter')
                    && json_encode($item->getOriginal('frontmatter')) !== json_encode($item->frontmatter));
            $pathToItemId[$itemData->path] = $item->id;
            $items++;
            ['count' => $sectionCount, 'changed_anchors' => $changedAnchors] = $this->upsertSections($source, $item, $itemData->sections);
            $sections += $sectionCount;

            if ($item->wasRecentlyCreated) {
                $this->recordChange($vault, $item, ItemChangeKindEnum::Created, null);
            } elseif (isset($previousPaths[$item->id])) {
                $this->recordChange($vault, $item, ItemChangeKindEnum::Moved, $changedAnchors, $previousPaths[$item->id]);
            } elseif ($isItemChanged || $changedAnchors !== []) {
                $this->recordChange($vault, $item, ItemChangeKindEnum::Updated, $changedAnchors);
            }
            $this->upsertTables($source, $item, $itemData->tables);
        }

        $links = $this->upsertLinks($source, $repo->edges, $pathToItemId, $this->linkKeysToItemId($repo, $pathToItemId));

        return [
            'items' => $items,
            'sections' => $sections,
            'links' => $links,
        ];
    }

    /**
     * Keyless files keep their identity on an unambiguous exact-content move. Edited moves require
     * an explicit key. A live path or explicit key always takes priority over inference.
     *
     * @return array<string, array{key: string, hash: string|null}>
     */
    private function identities(Source $source, BrainRepositoryData $repo): array
    {
        $current = Item::query()->where('source_id', $source->id)->get(['path', 'stable_key', 'identity_hash'])->keyBy('path');
        $identities = [];
        $unmatchedByHash = [];
        $claimedKeys = [];

        foreach ($repo->items as $item) {
            if (isset($identities[$item->path])) {
                throw new RuntimeException('Each item in a source must have a unique path.');
            }

            $hash = $this->identityHash($item);
            $existing = $current->get($item->path);
            $key = $hash !== null && $existing?->identity_hash !== null ? $existing->stable_key : $item->stableKey;
            $identities[$item->path] = ['key' => $key, 'hash' => $hash];

            if ($hash !== null && $existing === null) {
                $unmatchedByHash[$hash][] = $item->path;
            } else {
                $claimedKeys[$key] = true;
            }
        }

        $missingByHash = $current->reject(fn (Item $item): bool => $item->identity_hash === null
                || isset($identities[$item->path]) || isset($claimedKeys[$item->stable_key]))->groupBy('identity_hash');

        $inferredMoves = [];

        foreach ($unmatchedByHash as $hash => $paths) {
            $missing = $missingByHash->get($hash);

            if (count($paths) === 1 && $missing?->count() === 1) {
                $key = $missing->sole()->stable_key;
                $identities[$paths[0]] = ['key' => $key, 'hash' => $hash];
                $claimedKeys[$key] = true;
                $inferredMoves[$paths[0]] = true;
            }
        }

        foreach ($unmatchedByHash as $hash => $paths) {
            foreach ($paths as $path) {
                if (isset($inferredMoves[$path])) {
                    continue;
                }

                $key = $identities[$path]['key'];

                if (isset($claimedKeys[$key])) {
                    // This path-derived name already belongs to a moved item. Keep its URI and
                    // assign the new file a key that it will retain through future syncs.
                    $key = mb_substr($key, 0, 218).'~'.Str::uuid7();
                    $identities[$path] = ['key' => $key, 'hash' => $hash];
                }

                $claimedKeys[$key] = true;
            }
        }

        return $identities;
    }

    private function identityHash(ItemData $item): ?string
    {
        foreach (['stable_key', 'permalink', 'key'] as $name) {
            $value = $item->frontmatter[$name] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return null;
            }
        }

        $content = $item->adapter === 'asset' ? $this->assetHash($item) : $item->body;

        return hash('sha256', json_encode([$item->adapter, $item->frontmatter, $content], JSON_THROW_ON_ERROR));
    }

    /**
     * Remove index rows for this source whose paths are absent from the current read.
     *
     * Scoped to `source_id` only so other organisations and sources stay untouched.
     * Cascades clear sections, links and structured tables; SQLite FTS rows are
     * dropped explicitly because mass deletes skip model observers.
     *
     * @param  list<array-key>  $keptKeys
     */
    private function pruneStaleItems(Source $source, array $keptKeys, VaultVersion $vault): void
    {
        $staleQuery = Item::query()->where('source_id', $source->id);

        if ($keptKeys !== []) {
            $staleQuery->whereNotIn('stable_key', array_map('strval', $keptKeys));
        }

        $staleItemIds = array_values(array_map(
            static fn (mixed $itemId): string => (string) $itemId,
            $staleQuery->pluck('id')->all(),
        ));

        if ($staleItemIds === []) {
            return;
        }

        $this->searchIndex->deleteByItemIds($staleItemIds);

        foreach (Item::query()->whereIn('id', $staleItemIds)->get() as $staleItem) {
            $this->recordChange($vault, $staleItem, ItemChangeKindEnum::Removed, null);
        }

        Item::query()->whereIn('id', $staleItemIds)->delete();
    }

    /**
     * Make room for swaps and path reuse under the unique live-path index.
     *
     * @param  array<array-key, string>  $pathsByKey
     * @return array<string, string>
     */
    private function vacateMovedPaths(Source $source, array $pathsByKey, VaultVersion $vault): array
    {
        $previousPaths = [];

        foreach (Item::query()->where('source_id', $source->id)->lazyById() as $item) {
            if (($pathsByKey[$item->stable_key] ?? null) === $item->path) {
                continue;
            }

            $previousPaths[$item->id] = $item->path;
            ItemAlias::query()->create([
                'item_id' => $item->id,
                'organisation_id' => $item->organisation_id,
                'company_id' => $item->company_id,
                'product_id' => $item->product_id,
                'path' => $item->path,
                'area' => $item->area,
                'visibility' => $item->visibility->value,
                'personal_data_consent_id' => $item->personal_data_consent_id,
                'vault_sequence' => $vault->sequence,
            ]);
            $item->forceFill(['path' => '/'.$item->id])->save();
        }

        return $previousPaths;
    }

    /**
     * Appends what this sync did to an item (#228); removed items keep this row as a tombstone.
     *
     * @param  list<string>|null  $changedAnchors  For an update, the sections whose content changed, appeared or disappeared.
     */
    private function recordChange(VaultVersion $vault, Item $item, ItemChangeKindEnum $kind, ?array $changedAnchors, ?string $previousPath = null): void
    {
        // A move or edit can still mention a previous sensitive path or removed section anchor.
        $consentId = $item->personal_data_consent_id ?? ($item->getPrevious()['personal_data_consent_id'] ?? null);

        ItemChange::query()->create([
            'organisation_id' => $item->organisation_id,
            'company_id' => $item->company_id,
            'product_id' => $item->product_id,
            'source_id' => $item->source_id,
            'item_id' => $item->id,
            'vault_version_id' => $vault->id,
            'kind' => $kind,
            'stable_key' => $item->stable_key,
            'path' => $item->path,
            'previous_path' => $previousPath,
            'title' => $item->title,
            'area' => $item->area,
            'visibility' => $consentId === null ? $item->visibility : VisibilityEnum::Restricted,
            'personal_data_consent_id' => $consentId,
            'trust_level' => $item->trust_level,
            'status' => $item->status,
            'superseded_by' => $item->superseded_by,
            'commit' => $item->commit,
            'changed_sections' => $changedAnchors,
            'changed_at' => now(),
        ]);
    }

    private function upsertItem(Source $source, ItemData $itemData, string $commit, string $stableKey, ?string $identityHash): Item
    {
        $item = Item::query()->firstOrNew([
            'source_id' => $source->id,
            'stable_key' => $stableKey,
        ]);
        $attributes = [
            'organisation_id' => $source->organisation_id,
            'company_id' => $source->company_id,
            'product_id' => $source->product_id,
            'path' => $itemData->path,
            'type' => $itemData->type,
            'area' => $itemData->area,
            'title' => $itemData->title,
            'summary' => $itemData->summary,
            'visibility' => $itemData->visibility,
            'personal_data_consent_id' => $itemData->hasPersonalData ? $source->personal_data_consent_id : null,
            'trust_level' => $source->trust_level,
            'severity' => $itemData->applicability?->severity,
            'applies_to' => $itemData->applicability?->conditions,
            'commit' => $itemData->citation->commit ?? $commit,
            // An asset changes with its bytes, not with its description (#311).
            'content_hash' => hash('sha256', $itemData->path."\n".($itemData->adapter === 'asset' ? $this->assetHash($itemData) : $itemData->body)),
            'identity_hash' => $identityHash,
            'token_estimate' => $itemData->tokenEstimate(),
            'frontmatter' => $itemData->frontmatter === [] ? null : $itemData->frontmatter,
            'decision_date' => $itemData->decisionDate,
            'effective_date' => $itemData->effectiveDate,
            'review_date' => $itemData->reviewDate,
            'resolution_key' => $itemData->resolutionKey,
            'status' => ItemStatusEnum::fromFrontmatter($itemData->frontmatter),
            'superseded_by' => is_string($itemData->frontmatter['superseded_by'] ?? null) && trim($itemData->frontmatter['superseded_by']) !== ''
                ? trim($itemData->frontmatter['superseded_by'])
                : null,
        ];

        if (! $item->exists) {
            $priorId = ItemRevision::query()->where('source_id', $source->id)->where('stable_key', $stableKey)->value('item_id');

            if (is_string($priorId)) {
                $item->forceFill(['id' => $priorId]);
            }
        }

        $item->fill($attributes)->save();

        return $item;
    }

    /**
     * @param  list<SectionData>  $sections
     * @return array{count: int, changed_anchors: list<string>}
     */
    private function upsertSections(Source $source, Item $item, array $sections): array
    {
        $count = 0;
        $seenAnchors = [];
        $changedAnchors = [];

        foreach ($sections as $section) {
            $stored = ItemSection::query()->updateOrCreate(
                [
                    'item_id' => $item->id,
                    'anchor' => $section->anchor,
                ],
                [
                    'organisation_id' => $source->organisation_id,
                    'company_id' => $source->company_id,
                    'product_id' => $source->product_id,
                    'heading' => $section->heading,
                    'level' => $section->level,
                    'position' => $section->position,
                    'body' => $section->body,
                    'markdown' => $section->markdown === '' ? null : $section->markdown,
                    'token_estimate' => $section->tokenEstimate(),
                    'blocks' => $section->blocks === [] ? null : array_map(
                        static fn ($block): array => $block->toArray(),
                        $section->blocks,
                    ),
                ],
            );
            // New or changed text needs a fresh embedding (#226); unchanged sections keep theirs.
            if (! $item->hasPersonalData() && ($stored->wasRecentlyCreated || $stored->wasChanged(['heading', 'body']))) {
                $this->sectionsToEmbed[] = $stored->id;
            }

            if ($stored->wasRecentlyCreated || $stored->wasChanged(['heading', 'body', 'markdown'])) {
                $changedAnchors[] = $section->anchor;
            }

            $seenAnchors[] = $section->anchor;
            $count++;
        }

        $removedSections = ItemSection::query()->where('item_id', $item->id);

        if ($seenAnchors !== []) {
            $removedSections->whereNotIn('anchor', $seenAnchors);
        }

        foreach ($removedSections->pluck('anchor')->all() as $removedAnchor) {
            $changedAnchors[] = (string) $removedAnchor;
        }

        $removedSections->delete();

        return ['count' => $count, 'changed_anchors' => $changedAnchors];
    }

    /**
     * Replace structured tables for an item with the reader's current tables.
     *
     * @param  list<StructuredTableData>  $tables
     */
    private function upsertTables(Source $source, Item $item, array $tables): void
    {
        StructuredRow::query()->where('item_id', $item->id)->delete();
        StructuredTable::query()->where('item_id', $item->id)->delete();

        foreach ($tables as $tableData) {
            $table = StructuredTable::query()->create([
                'item_id' => $item->id,
                'organisation_id' => $source->organisation_id,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
                'table_key' => $tableData->tableKey,
                'columns' => $tableData->columns,
                'position' => $tableData->position,
            ]);

            $rowPosition = 0;

            foreach ($tableData->values as $rowValues) {
                StructuredRow::query()->create([
                    'structured_table_id' => $table->id,
                    'item_id' => $item->id,
                    'organisation_id' => $source->organisation_id,
                    'company_id' => $source->company_id,
                    'product_id' => $source->product_id,
                    'values' => $rowValues,
                    'position' => $rowPosition,
                ]);
                $rowPosition++;
            }
        }
    }

    /**
     * Lower-cased names a link may use for an item (#242): its title, stable key and file name
     * without `.md`. Wiki links usually name the title (`[[Knowledge Base]]`), which the file name
     * alone does not match. On a clash the first item read keeps the name.
     *
     * @param  array<string, string>  $pathToItemId
     * @return array<string, string>
     */
    private function linkKeysToItemId(BrainRepositoryData $repo, array $pathToItemId): array
    {
        $keysToItemId = [];

        foreach ($repo->items as $itemData) {
            $itemId = $pathToItemId[$itemData->path] ?? null;

            if ($itemId === null) {
                continue;
            }

            foreach ([$itemData->title, $itemData->stableKey, basename($itemData->path, '.md')] as $name) {
                $key = mb_strtolower(trim($name));

                if ($key !== '' && ! isset($keysToItemId[$key])) {
                    $keysToItemId[$key] = $itemId;
                }
            }
        }

        return $keysToItemId;
    }

    /**
     * @param  list<LinkEdgeData>  $edges
     * @param  array<string, string>  $pathToItemId
     * @param  array<string, string>  $keysToItemId  From {@see self::linkKeysToItemId()}.
     */
    private function upsertLinks(Source $source, array $edges, array $pathToItemId, array $keysToItemId): int
    {
        $fromIds = array_values($pathToItemId);
        $aliases = [];

        if ($fromIds !== []) {
            ItemLink::query()->whereIn('from_item_id', $fromIds)->delete();
            // A new document at an old path wins over a historical alias.
            $aliases = DB::table('item_aliases')->join('items', 'items.id', '=', 'item_aliases.item_id')
                ->where('items.source_id', $source->id)->orderBy('item_aliases.vault_sequence')->orderBy('item_aliases.id')
                ->pluck('item_aliases.item_id', 'item_aliases.path')->all();
        }

        $targetPaths = $pathToItemId + $aliases;

        $count = 0;
        foreach ($edges as $edge) {
            $fromId = $pathToItemId[$edge->fromPath] ?? null;
            if ($fromId === null) {
                continue;
            }

            // A relative target first resolves against the linking file's folder (#311), so two
            // `logo.png` in different folders never mix; then by path, name, title or key.
            $relativePath = $this->pathRelativeTo($edge->fromPath, $edge->target);
            $toId = ($relativePath !== null ? ($targetPaths[$relativePath] ?? null) : null)
                ?? $this->resolveLinkTarget($edge->target, $targetPaths, $keysToItemId);

            ItemLink::query()->create([
                'from_item_id' => $fromId,
                'to_item_id' => $toId,
                'organisation_id' => $source->organisation_id,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
                'target' => $edge->target,
                'relation' => $edge->relation,
                'origin' => $edge->origin->value,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Resolves a link target by path, file name, title or stable key (case-insensitive), with
     * any `#heading` or `|label` left out.
     *
     * @param  array<string, string>  $pathToItemId
     * @param  array<string, string>  $keysToItemId
     */
    private function resolveLinkTarget(string $target, array $pathToItemId, array $keysToItemId): ?string
    {
        $normalized = trim($target);
        $normalized = preg_replace('/^\[\[|\]\]$/', '', $normalized) ?? $normalized;
        $normalized = trim(explode('|', explode('#', $normalized)[0])[0]);
        $normalized = rawurldecode(ltrim($normalized, './'));

        if ($normalized === '') {
            return null;
        }

        if (isset($pathToItemId[$normalized])) {
            return $pathToItemId[$normalized];
        }

        foreach ($pathToItemId as $path => $id) {
            if ($path === $normalized.'.md' || str_ends_with($path, '/'.$normalized)) {
                return $id;
            }
        }

        $key = mb_strtolower(preg_replace('/\.md$/i', '', $normalized) ?? $normalized);

        return $keysToItemId[$key] ?? $keysToItemId[mb_strtolower(basename($key))] ?? null;
    }

    /**
     * The SHA-256 of an asset item's bytes, as the reader recorded it (#311).
     */
    private function assetHash(ItemData $itemData): string
    {
        $asset = $itemData->frontmatter['asset'] ?? null;

        return is_array($asset) && is_string($asset['sha256'] ?? null) ? $asset['sha256'] : '';
    }

    /**
     * A relative link target resolved against the linking file's folder (`../brand/logo.svg` from
     * `notes/brand.md` is `brand/logo.svg`), or null for an absolute or external target.
     */
    private function pathRelativeTo(string $fromPath, string $target): ?string
    {
        $target = rawurldecode(trim(explode('#', explode('?', $target)[0])[0]));

        if ($target === '' || str_starts_with($target, '/') || preg_match('#^[a-z][a-z\d+.-]*:#i', $target) === 1) {
            return null;
        }

        $parts = [];
        $folder = dirname($fromPath);

        foreach (explode('/', ($folder === '.' ? '' : $folder.'/').$target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return $parts === [] ? null : implode('/', $parts);
    }
}
