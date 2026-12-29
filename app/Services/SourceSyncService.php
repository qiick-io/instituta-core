<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\EndCoveredLessonsAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\ReconcileGapPullRequestsAction;
use App\Actions\WithdrawUnsupportedGapDraftsAction;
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
use App\Brain\Support\IndexStringService;
use App\Data\GitSourceSyncPlanData;
use App\Enums\ItemChangeKindEnum;
use App\Enums\QuotaMetricEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Exceptions\GitRemoteAuthException;
use App\Exceptions\ItemIndexException;
use App\Exceptions\QuotaExceededException;
use App\Exceptions\SourceDatabaseBusyException;
use App\Exceptions\SourceSyncChunkException;
use App\Exceptions\SourceSyncSettingsChangedException;
use App\Jobs\EmbedItemSectionJob;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Product;
use App\Models\Source;
use App\Models\SourceVersion;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Notifications\SyncFailedNotification;
use App\Notifications\SyncFinishedNotification;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PDOException;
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
 *
 * @phpstan-type ItemIdentity array{key: string, hash: string|null}
 */
final class SourceSyncService
{
    private const int LOCK_SECONDS = 900;

    private const int INDEX_BYTE_LIMIT = 4 * 1024 * 1024;

    // Revision JSON embeds the stored JSON fields as strings, with escaped quotes and backslashes.
    private const int ITEM_BYTE_LIMIT = 768 * 1024;

    private const int INDEX_ROW_LIMIT = 500;

    private const int MYSQL_INDEX_ITEM_TARGET = 5;

    private const int MYSQL_INDEX_ROW_TARGET = 125;

    private const int MYSQL_INDEX_BYTE_TARGET = 1024 * 1024;

    private const int SNAPSHOT_BATCH_SIZE = 100;

    private const int DIAGNOSTIC_BYTE_LIMIT = 256 * 1024;

    private const int PUBLICATION_ATTEMPTS = 3;

    private const string ITEM_INDEX_FAILED = 'item_index_failed';

    private const string TRUST_DECLARATION_CHECKED = 'trust_declaration_checked';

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
        private readonly SourceSyncChunkService $chunks = new SourceSyncChunkService,
        private readonly GitSourceSyncPlanService $gitPlans = new GitSourceSyncPlanService,
        private readonly GitSourceLinkService $gitLinks = new GitSourceLinkService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function sync(Source $source, bool $isForced = true, ?string $lockOwner = null, ?string $jobId = null, bool $shouldRebuild = false): array
    {
        // Inline syncs and queued jobs share the mirror and must publish in preparation order.
        $lock = $this->lockFor($source->id, $lockOwner);

        try {
            if (! $lock->get()) {
                return [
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

            try {
                $current = $source->refresh();
                if ($current->provider === SourceProviderEnum::Native) {
                    return ['reason' => 'sync_not_supported'];
                }

                if ($current->scope_rewrite_id !== null) {
                    return ['reason' => 'source_moving'];
                }

                $report = $this->syncLocked($current, $isForced, $jobId, $shouldRebuild);
                if (! isset($report['reason'])) {
                    // Also without a new commit: a lesson can become ready after its rule arrived.
                    rescue(static fn () => app(EndCoveredLessonsAction::class)->execute($current->id));
                }

                return $report;
            } finally {
                try {
                    $lock->release();
                } catch (Throwable $exception) {
                    if (! $this->chunks->isConnectionLost($exception)) {
                        throw $exception;
                    }
                }
            }
        } catch (Throwable $exception) {
            if (! $this->chunks->isConnectionLost($exception)) {
                throw $exception;
            }

            throw new SourceSyncChunkException('source preparation', 1);
        }
    }

    /**
     * Settle only the sync that the failed queue attempt owned. Leave the lease in place
     * because a timed-out worker may still have a Git child writing the scratch mirror.
     */
    public function recordInterruptedSync(string $sourceId, string $lockOwner): void
    {
        $lock = Cache::restoreLock($this->lockName($sourceId), $lockOwner);

        if (! $lock instanceof CacheLock || ! $lock->isOwnedByCurrentProcess()) {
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

    /** Preserve the last publication and its declaration while reporting why the worker yielded. */
    public function recordDatabaseBusy(string $sourceId, bool $isRunning): void
    {
        DB::transaction(static function () use ($sourceId, $isRunning): void {
            $source = Source::query()->lockForUpdate()->find($sourceId);
            if ($source === null || ($source->sync_status === SyncStatusEnum::Syncing) !== $isRunning || $source->scope_rewrite_id !== null) {
                return;
            }

            $source->forceFill([
                'sync_status' => $isRunning ? SyncStatusEnum::Restarting : $source->sync_status,
                'last_sync_report' => [...($source->last_sync_report ?? []), 'reason' => 'database_busy'],
            ])->save();
        }, attempts: 3);
    }

    /** Shares the sync lease with source ownership moves. */
    public function lockFor(string $sourceId, ?string $owner = null): Lock
    {
        return Cache::lock($this->lockName($sourceId), self::LOCK_SECONDS, $owner);
    }

    private function lockName(string $sourceId): string
    {
        return 'instituta.source-sync:'.$sourceId;
    }

    /** @return array<string, mixed> */
    private function syncLocked(Source $source, bool $isForced, ?string $jobId, bool $shouldRebuild): array
    {
        $statusBeforeSync = $source->sync_status;
        $this->sectionsToEmbed = [];
        $snapshot = null;
        $counts = ['items' => 0, 'sections' => 0, 'links' => 0, 'issues' => []];

        try {
            app(SourceSyncProgressService::class)->record($source);
            $source->forceFill([
                'sync_status' => SyncStatusEnum::Syncing,
            ])->save();

            $this->denylist->assertAllowed($source->name, $source->remote_url, $source->local_path);

            $workspace = $this->prepareWorkspace($source);
            [$readRoot, $commit, $versions] = $workspace;
            $git = $workspace['git'] ?? null;
            $hasReplacedHistory = $git !== null && $this->capTrustForReplacedHistory($source, $git['mirror'], $commit);

            $denylist = $this->denylist->tokens();
            $fingerprintKey = $git === null ? 'local_index_fingerprint' : 'git_index_fingerprint';
            $fingerprint = $git === null
                ? hash('sha256', serialize([app(IngestFingerprintService::class)->fingerprint(), $source->default_visibility->value, $denylist]))
                : $this->gitPlans->fingerprint($source, $git['blobs'], $denylist);
            $canReuse = ! $shouldRebuild
                && ($source->last_sync_report[$fingerprintKey] ?? null) === $fingerprint
                && $this->hasReusableIndex($source, $statusBeforeSync);

            if ($canReuse && ! $isForced && $this->isSameCommit($source, $commit)) {
                $report = $this->skipUnchanged($source, $commit);
                if ($git !== null) {
                    $this->reconcileGapPullRequests($source, $git['mirror'], $commit);
                }

                return $report;
            }

            try {
                if ($jobId === null || ! VaultVersion::query()->useWritePdo()->where('sync_source_id', $source->id)->where('sync_job_id', $jobId)->exists()) {
                    $this->quotas->consume(
                        organisationId: $source->organisation_id,
                        metric: QuotaMetricEnum::SourceSyncs,
                        companyId: $source->company_id,
                    );
                }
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
            $snapshotReadRoot = null;
            if (isset($workspace['local_state'])) {
                $snapshot = storage_path('app/instituta/snapshots/'.Str::uuid7());
                $snapshotReadRoot = app(LocalSourceSnapshotService::class)->copy($source->id, $readRoot, $snapshot, $workspace['local_state'], $canReuse);
            } else {
                $paths->assertNoSymlinks(is_dir($readRoot) ? $readRoot : ($git['mirror'] ?? $readRoot));
            }

            $base = $git !== null && $canReuse ? $this->snapshots->latest($source) : null;
            $current = $this->currentItems($source);
            $plan = $git !== null
                ? $this->gitPlans->plan($source, $git['mirror'], $readRoot, $commit, $git['blobs'], $current, $fingerprint, $canReuse)
                : null;
            $repo = $this->reader->read(new ReadRequestData(
                path: $snapshotReadRoot ?? $readRoot,
                source: $source->name,
                commit: $commit,
                denylist: $denylist,
                allowsPersonalData: $source->personal_data_consent_id !== null,
                sourceVisibility: $source->default_visibility,
            ), $plan?->paths, $plan?->cachedManifest);

            foreach ($repo->items as $item) {
                if ($item->adapter === 'asset' && ! $item->hasPersonalData) {
                    $this->assets->store($source->organisation_id, rtrim($repo->path, '/').'/'.$item->path, $this->assetHash($item));
                }
            }

            $declared = $repo->manifest?->trustLevel;
            $source->trust_level = $declared?->cappedBy($source->maximum_trust_level) ?? $source->maximum_trust_level;
            $vault = $this->upsertIndex($source, $repo, $commit, $counts, $jobId, $current, $plan, $base);

            $versionCount = 0;
            foreach (array_chunk($versions ?: [['label' => 'HEAD', 'commit' => $commit]], SourceSyncChunkService::ITEM_LIMIT) as $position => $batch) {
                $versionCount += $this->chunks->run($source, $vault, 'source versions', $position + 1,
                    fn (Source $current): int => $this->upsertVersions($current, $batch));
            }

            $skipped = [...($plan->preservedSkips ?? []), ...array_map(static fn (SkippedFileData $skip): array => $skip->toArray(), $repo->skipped)];
            $issues = array_map(static fn (ValidationIssueData $issue): array => $issue->toArray(),
                [...$counts['issues'], ...$repo->issues, ...$this->unregisteredProductWarnings($source)]);
            if ($hasReplacedHistory) {
                $issues[] = (new ValidationIssueData('', 'git_history_changed',
                    'Repository history changed. Review the source before restoring authoritative trust.', severity: 'warning'))->toArray();
            }

            if ($plan?->isIncremental) {
                foreach ((array) ($source->last_sync_report['issues'] ?? []) as $issue) {
                    if (is_array($issue) && ($issue['code'] ?? null) === 'hidden_markup' && is_string($issue['path'] ?? null)
                        && isset($plan->blobs[$issue['path']]) && ! in_array($issue['path'], $plan->paths, true)) {
                        $issues[] = $issue;
                    }
                }
            }

            $report = [
                'items_upserted' => $counts['items'],
                'sections_upserted' => $counts['sections'],
                'links_upserted' => $counts['links'],
                ...$this->boundedDiagnostics('skipped', $skipped),
                ...$this->boundedDiagnostics('issues', $issues),
                'versions_upserted' => $versionCount,
                'commit' => $commit,
                'read_path' => $snapshot === null ? $repo->path : $readRoot,
                'files_read' => $repo->filesRead,
                ...($plan === null ? ['local_index_fingerprint' => $fingerprint] : [
                    'git_sync_mode' => $plan->isIncremental ? 'incremental' : 'full',
                    'git_index_fingerprint' => $plan->fingerprint,
                    'git_manifest_sha' => $plan->blobs['instituta.json'] ?? null,
                    'git_manifest_parsed' => $repo->manifest !== null,
                    'git_manifest_visibility' => $repo->manifest?->defaultVisibility?->value,
                    'git_has_index_errors' => $counts['issues'] !== [] || in_array('unreadable', array_column($skipped, 'reason'), true),
                ]),
                Source::DECLARED_TRUST_REPORT_KEY => $declared?->value,
                self::TRUST_DECLARATION_CHECKED => true,
                'visibility_capped_count' => Item::query()->useWritePdo()->where('source_id', $source->id)
                    ->whereIn('declared_visibility', array_column($source->default_visibility->widerLevels(), 'value'))->count(),
            ];
            $this->publish($source, $vault, $commit, $report, ($plan->preservedPaths ?? []) !== [], $snapshot);
        } catch (SourceSyncSettingsChangedException|SourceDatabaseBusyException $exception) {
            if ($exception instanceof SourceDatabaseBusyException) {
                $this->recordDatabaseBusy($source->id, isRunning: true);
            } else {
                Source::query()->whereKey($source->id)->where('sync_status', SyncStatusEnum::Syncing)
                    ->update(['sync_status' => SyncStatusEnum::Restarting]);
            }

            return [
                'reason' => $exception instanceof SourceDatabaseBusyException ? 'database_busy' : 'sync_restarting',
                'message' => $exception->getMessage(),
                'items_upserted' => $counts['items'],
                'sections_upserted' => $counts['sections'],
                'links_upserted' => $counts['links'],
            ];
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
            $isConnectionLost = $exception instanceof SourceSyncChunkException || $this->chunks->isConnectionLost($exception);
            $report = [
                'reason' => $isConnectionLost ? 'database_connection_lost' : 'sync_failed',
                'message' => match (true) {
                    $exception instanceof SourceSyncChunkException => $exception->getMessage(),
                    $isConnectionLost => 'The database connection was lost during source sync. Retry the sync to finish publishing.',
                    // Laravel wraps some database errors in a PDOException whose message holds the SQL and its bindings.
                    $exception instanceof QueryException, $exception instanceof PDOException => 'The database could not publish this source.',
                    default => $exception->getMessage(),
                },
                'items_upserted' => $counts['items'],
                'sections_upserted' => $counts['sections'],
                'links_upserted' => $counts['links'],
                'skipped' => [],
                ...$this->boundedDiagnostics('issues', array_map(static fn (ValidationIssueData $issue): array => $issue->toArray(), $counts['issues'])),
                'versions_upserted' => $versionCount ?? 0,
            ];

            if ($isConnectionLost) {
                $report['is_retryable'] = true;
                if ($exception instanceof SourceSyncChunkException) {
                    $report['phase'] = $exception->phase;
                    $report['chunk'] = $exception->chunk;
                }
            }

            try {
                return $this->fail($source, $report);
            } catch (Throwable $reportException) {
                if (! $this->chunks->isConnectionLost($reportException)) {
                    throw $reportException;
                }

                throw $exception instanceof SourceSyncChunkException ? $exception : new SourceSyncChunkException('source sync', 1);
            }
        } finally {
            if ($snapshot !== null) {
                File::deleteDirectory($snapshot);
                app(LocalSourceSnapshotService::class)->deleteDisplacedCopy($source->id);
            }
        }

        if ($git !== null) {
            $this->reconcileGapPullRequests($source, $git['mirror'], $commit);
        }

        try {
            $this->mergedProposals->markMergedIn($source, $vault);
            activity('sync')
                ->performedOn($source)
                ->event('source.synced')
                ->withProperties([
                    'organisation_id' => $source->organisation_id,
                    'status' => SyncStatusEnum::Ok->value,
                    'commit' => $commit,
                    'items_upserted' => $report['items_upserted'],
                    'sections_upserted' => $report['sections_upserted'],
                    'visibility_capped_count' => $report['visibility_capped_count'],
                ])
                ->log('source.synced');

            if ($skipped !== []) {
                app(ActivityEventLoggerService::class)->scannerSkips($source, $skipped);
            }

            app(NotifyOrganisationUsersService::class)->notifyAboutSource(
                $source,
                new SyncFinishedNotification(
                    source: $source,
                    itemsUpserted: (int) $report['items_upserted'],
                ),
            );
        } catch (Throwable $exception) {
            Log::warning('A published source sync could not finish its audit, proposal or notification work.', ['source_id' => $source->id, 'exception_type' => $exception::class]);
        }

        return $report;
    }

    /** A PR lookup failure leaves its gaps linked and must never fail a published sync. */
    private function reconcileGapPullRequests(Source $source, string $mirror, string $commit): void
    {
        try {
            app(ReconcileGapPullRequestsAction::class)->execute($source, $mirror, $commit);
        } catch (Throwable $exception) {
            Log::warning('A source sync could not check its linked gap pull requests.', ['source_id' => $source->id, 'exception_type' => $exception::class]);
        }
    }

    /**
     * Store enough detail to diagnose the sync without letting diagnostics grow a single SQL packet.
     *
     * @param  list<array<string, string>>  $entries
     * @return array<string, int|list<array<string, string>>>
     */
    private function boundedDiagnostics(string $name, array $entries): array
    {
        $stored = [];
        $bytes = 0;
        foreach ($entries as $entry) {
            $bytes += strlen(json_encode($entry, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
            if ($bytes > self::DIAGNOSTIC_BYTE_LIMIT) {
                return [$name => $stored, $name.'_omitted' => count($entries) - count($stored)];
            }

            $stored[] = array_map(static fn (string $value): string => mb_scrub($value, 'UTF-8'), $entry);
        }

        return [$name => $stored];
    }

    /** @param array<string, mixed> $report */
    private function publish(Source $source, VaultVersion $vault, string $commit, array $report, bool $shouldVerifySourceMemberships, ?string $localSnapshot): void
    {
        for ($attempt = 1; $attempt <= self::PUBLICATION_ATTEMPTS; $attempt++) {
            $previous = $this->snapshots->latest($source);
            $borrowed = $this->snapshots->borrowedMemberships($vault, $source)
                ->select('memberships.item_id')->lazyById(self::SNAPSHOT_BATCH_SIZE, 'memberships.item_id', 'item_id')
                ->pluck('item_id')->chunk(self::SNAPSHOT_BATCH_SIZE);
            foreach ($borrowed as $position => $ids) {
                $this->chunks->run($source, $vault, 'draft membership cleanup', $position + 1,
                    fn () => DB::table('vault_version_items')->where('vault_version_id', $vault->id)->whereIn('item_id', $ids->all())->delete());
            }

            if ($previous !== null) {
                $memberships = $this->snapshots->borrowedMemberships($previous, $source)
                    ->select('memberships.item_id')->lazyById(self::SNAPSHOT_BATCH_SIZE, 'memberships.item_id', 'item_id')
                    ->pluck('item_id')->chunk(self::SNAPSHOT_BATCH_SIZE);
                foreach ($memberships as $position => $ids) {
                    $this->chunks->run($source, $vault, 'vault membership copy', $position + 1, function () use ($previous, $vault, $ids): void {
                        // MySQL materialises a temporary table for INSERT SELECT on the same table.
                        $rows = DB::table('vault_version_items')->useWritePdo()->where('vault_version_id', $previous->id)
                            ->whereIn('item_id', $ids->all())->get(['item_id', 'item_revision_id'])
                            ->map(static fn (object $row): array => [
                                'vault_version_id' => $vault->id,
                                'item_id' => $row->item_id,
                                'item_revision_id' => $row->item_revision_id,
                            ])->all();
                        DB::table('vault_version_items')->insert($rows);
                    });
                }
            }

            $isPublished = $this->chunks->run($source, $vault, 'vault publication', $attempt, function (Source $current) use ($source, $vault, $commit, $previous, $report, $shouldVerifySourceMemberships, $localSnapshot): bool {
                if (! $this->snapshots->complete($vault, $current, $commit, $previous, $shouldVerifySourceMemberships)) {
                    return false;
                }

                $current->forceFill([
                    'trust_level' => $source->trust_level,
                    'ingest_state' => 'active',
                    'content_state' => 'visible',
                    'last_synced_commit' => $commit,
                    'sync_status' => SyncStatusEnum::Ok,
                    'last_synced_at' => now(),
                    'last_sync_report' => $report,
                ])->save();

                if ($localSnapshot !== null) {
                    // The source row lock serialises retention with relocation, revocation and erasure.
                    app(LocalSourceSnapshotService::class)->retain($current->id, $localSnapshot);
                }

                return true;
            });
            if ($isPublished) {
                return;
            }
        }

        throw new RuntimeException('The organisation vault changed during publication. Retry the source sync.');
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
     * Reuse only a completed index with current reader settings. A failed or interrupted run
     * can have partially updated live rows, so its next sync rebuilds from the checkout.
     */
    private function hasReusableIndex(Source $source, SyncStatusEnum $statusBeforeSync): bool
    {
        return in_array($statusBeforeSync, [SyncStatusEnum::Ok, SyncStatusEnum::Queued], true)
            && ($source->last_sync_report[self::TRUST_DECLARATION_CHECKED] ?? false) === true
            && ($source->last_sync_report['git_has_index_errors'] ?? false) === false
            && ! in_array(self::ITEM_INDEX_FAILED, Arr::pluck((array) ($source->last_sync_report['issues'] ?? []), 'code'), true);
    }

    private function isSameCommit(Source $source, string $commit): bool
    {
        return $source->last_synced_commit === $commit && preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $commit) === 1;
    }

    /**
     * Records the check without rebuilding the index or spending the tenant's sync quota.
     *
     * @return array<string, mixed>
     */
    private function skipUnchanged(Source $source, string $commit): array
    {
        DB::transaction(function () use ($source): void {
            $this->chunks->lockSource($source)->forceFill([
                'sync_status' => SyncStatusEnum::Ok,
                'last_synced_at' => now(),
            ])->save();
        }, attempts: 3);

        return [
            'skipped_unchanged' => true, 'commit' => $commit, 'items_upserted' => 0, 'files_read' => 0,
            'visibility_capped_count' => $source->last_sync_report['visibility_capped_count'] ?? 0,
        ];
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

            if ($current->provider !== SourceProviderEnum::Local && isset($current->last_sync_report['read_path'])) {
                $report['read_path'] = $current->last_sync_report['read_path'];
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

        app(NotifyOrganisationUsersService::class)->notifyAboutSource(
            $source,
            new SyncFailedNotification(
                source: $source,
                reason: (string) ($report['reason'] ?? 'sync_failed'),
            ),
        );

        return $report;
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, local_state?: SourcePathState, git?: array{mirror: string, blobs: array<string, string>}}
     */
    private function prepareWorkspace(Source $source): array
    {
        return match ($source->provider) {
            SourceProviderEnum::Local => $this->prepareLocal($source),
            SourceProviderEnum::Git, SourceProviderEnum::Github => $this->prepareGitMirror($source),
            SourceProviderEnum::Native => throw new \LogicException('Native stores cannot sync.'),
        };
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, local_state: SourcePathState}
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

        return [$content, $commit, $versions, 'local_state' => $contentState];
    }

    /**
     * @return array{0: string, 1: string, 2: list<array{label: string, commit: string}>, git: array{mirror: string, blobs: array<string, string>}}
     */
    private function prepareGitMirror(Source $source): array
    {
        [$mirror, $commit, $versions, $blobs] = app(GitSourceSyncService::class)->prepare($source);
        try {
            $readRoot = app(SourcePathService::class)->subdirectory($mirror, $source->path);
        } catch (InvalidArgumentException $exception) {
            // Git has no empty directories. A previously valid scope can disappear when its
            // last tracked file is removed, and its indexed items still need to be pruned.
            $readRoot = $source->last_sync_report['read_path'] ?? null;
            if ($source->last_synced_commit === null || ! is_string($readRoot)
                || ! str_starts_with($readRoot, $mirror.'/') || is_dir($readRoot)) {
                throw $exception;
            }
        }

        return [$readRoot, $commit, $versions, 'git' => ['mirror' => $mirror, 'blobs' => $blobs]];
    }

    /** Demote before indexing replaced history, using the existing source trust confirmation to restore it. */
    private function capTrustForReplacedHistory(Source $source, string $mirror, string $commit): bool
    {
        $previousCommit = $source->last_synced_commit;
        if ($source->maximum_trust_level !== TrustLevelEnum::Authoritative || $previousCommit === null || $previousCommit === $commit
            || app(GitSourceSyncService::class)->hasAncestor($mirror, $previousCommit, $commit)) {
            return false;
        }

        DB::transaction(function () use ($source): void {
            $current = $this->chunks->lockSource($source)->refresh();
            if ($source->last_synced_commit !== $current->last_synced_commit) {
                throw new SourceSyncSettingsChangedException('Source history changed while preparing the sync.');
            }

            $current->forceFill([
                'maximum_trust_level' => TrustLevelEnum::Reference,
                'trust_level' => $current->trust_level->cappedBy(TrustLevelEnum::Reference),
            ])->save();
            app(SourceTrustService::class)->recordCeilingChange($current, TrustLevelEnum::Authoritative, null);
            $source->setRawAttributes($current->getAttributes(), sync: true);
        }, attempts: 3);

        return true;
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
    private function upsertVersions(Source $source, array $versions): int
    {
        $count = 0;

        foreach ($versions as $version) {
            SourceVersion::query()->updateOrCreate(
                [
                    'source_id' => $source->id,
                    'label' => IndexStringService::fit($version['label']),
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
     * @return Collection<string, Item>
     */
    private function currentItems(Source $source): Collection
    {
        return Item::query()->useWritePdo()->where('source_id', $source->id)
            ->select(['id', 'stable_key', 'path', 'identity_hash', 'git_path', 'git_blob_sha', 'git_sidecar_sha'])
            ->lazyById(self::SNAPSHOT_BATCH_SIZE)->collect()->keyBy('path');
    }

    /**
     * Plan identities against the whole repository, then persist independent batches. A set of
     * files exchanging paths commits together, including its aliases, history and outbound links.
     *
     * @param  array{items: int, sections: int, links: int, issues: list<ValidationIssueData>}  $counts
     * @param  Collection<string, Item>  $current
     */
    private function upsertIndex(Source $source, BrainRepositoryData $repo, string $commit, array &$counts, ?string $jobId, Collection $current, ?GitSourceSyncPlanData $plan, ?VaultVersion $base): VaultVersion
    {
        $preservedPaths = $plan->preservedPaths ?? [];
        $preservedItems = $current->only(array_keys($preservedPaths));
        $current = $current->except(array_keys($preservedPaths));
        $items = [];
        $weights = [];
        $failedPaths = [];

        foreach ($repo->items as $item) {
            if (isset($items[$item->path])) {
                throw new RuntimeException('Each item in a source must have a unique path.');
            }

            try {
                $bytes = strlen(json_encode($item, JSON_THROW_ON_ERROR));
                $rows = 1 + count($item->sections) + count($item->edges) + count($item->tables)
                    + array_sum(array_map(static fn (StructuredTableData $table): int => count($table->values), $item->tables));

                if ($bytes > self::ITEM_BYTE_LIMIT || $rows > self::INDEX_ROW_LIMIT) {
                    throw new ItemIndexException($item->path, IndexStringService::fit($item->stableKey), 'The item exceeds the database indexing size limit. Split it into smaller files.');
                }

                $items[$item->path] = $item;
                $weights[$item->path] = ['bytes' => $bytes, 'rows' => $rows];
            } catch (JsonException|ItemIndexException $exception) {
                $failure = $exception instanceof ItemIndexException
                    ? $exception : ItemIndexException::forFailure($item->path, IndexStringService::fit($item->stableKey), $exception);
                $counts['issues'][] = $this->indexIssue($item, $failure->getMessage());
                $failedPaths[$item->path] = $failure->stableKey;
            }
        }

        $retainedPaths = $preservedPaths + array_fill_keys(array_map(IndexStringService::fitPath(...), array_keys($failedPaths)), true);
        $retainedKeys = array_fill_keys([...$preservedItems->pluck('stable_key')->all(), ...array_values(array_filter($failedPaths))], true);
        $keptKeys = $retainedKeys;
        $identities = $this->identities($current, $items, $retainedKeys);
        $groups = $this->pathGroups($identities, $current->map(static fn (Item $item): string => $item->stable_key)->all());
        $desiredKeys = array_fill_keys(array_column($identities, 'key'), true);
        $vault = DB::transaction(fn (): VaultVersion => $this->snapshots->begin($this->chunks->lockSource($source), $jobId), attempts: 3);
        $inbound = $plan !== null && $preservedPaths !== []
            ? $this->gitLinks->inboundTargets(array_values($current->map(static fn (Item $item): string => $item->id)->all()))
            : [];
        $edgesByPath = [];

        foreach ($repo->edges as $edge) {
            $edgesByPath[$edge->fromPath][] = $edge;
        }

        $pathToItemId = [];
        $linksByPath = [];
        $revisionBatches = [];
        $progress = app(SourceSyncProgressService::class);
        $progress->record($source, 0, count($items));

        foreach ($this->indexBatches($groups, $weights) as $position => $batch) {
            $paths = array_merge(...$batch);
            $weight = $this->batchWeight($paths, $weights);
            if ($this->exceedsBatchLimit(count($paths), $weight['rows'], $weight['bytes'])) {
                foreach ($paths as $path) {
                    $counts['issues'][] = $this->indexIssue($items[$path], 'The path changes exceed one indexing batch. Split the moves across multiple syncs.');
                    $retainedPaths[IndexStringService::fitPath($path)] = true;
                    $retainedKeys[$identities[$path]['key']] = true;
                }

                continue;
            }

            while ($paths !== []) {
                try {
                    $result = $this->chunks->run($source, $vault, 'item indexing', $position + 1,
                        fn (): array => $this->upsertIndexBatch($source, $commit, $vault, $repo->path, $paths, $items, $identities, $edgesByPath, $retainedPaths, $retainedKeys, $desiredKeys, $plan));
                    $counts['items'] += count($result['items']);
                    $progress->record($source, $counts['items'], count($items));
                    $counts['sections'] += $result['sections'];
                    $counts['links'] += array_sum(array_map('count', $result['links']));
                    $pathToItemId += $result['items'];
                    $linksByPath += $result['links'];
                    $revisionBatches[] = array_values($result['items']);
                    $this->queueEmbeddings();

                    foreach ($paths as $path) {
                        $keptKeys[$identities[$path]['key']] = true;
                    }

                    break;
                } catch (ItemIndexException $exception) {
                    foreach ($batch as $group) {
                        if (in_array($exception->path, $group, true)) {
                            $paths = array_values(array_diff($paths, $group));
                            $rejectedPaths = [$exception->path, ...array_diff($group, [$exception->path])];

                            foreach ($rejectedPaths as $path) {
                                $message = $path === $exception->path ? $exception->getMessage() : 'The item conflicts with a previous version kept after another item failed.';
                                $counts['issues'][] = $this->indexIssue($items[$path], $message);
                                $retainedPaths[IndexStringService::fitPath($path)] = true;
                                $retainedKeys[$identities[$path]['key']] = true;
                                $keptKeys[$identities[$path]['key']] = true;
                            }

                            break;
                        }
                    }
                }
            }
        }

        $retainedPathToItemId = [];
        $staleIds = [];
        foreach ($current as $item) {
            if (isset($retainedPaths[$item->path]) || isset($retainedKeys[$item->stable_key])) {
                $retainedPathToItemId[$item->path] = $item->id;
            } elseif (! isset($keptKeys[$item->stable_key])) {
                $staleIds[] = $item->id;
            }
        }

        foreach (array_chunk($staleIds, SourceSyncChunkService::ITEM_LIMIT) as $position => $batch) {
            $this->chunks->run($source, $vault, 'stale item pruning', $position + 1, fn () => $this->removeItems($vault, $batch));
        }

        $revisedBacklinks = $plan === null
            ? []
            : $this->gitLinks->resolve($source, $vault, array_values($pathToItemId), $inbound);

        if ($plan === null) {
            $this->resolveLinks($source, $vault, $repo, $pathToItemId, $retainedPathToItemId, $linksByPath);
        }

        // A resumed draft may already contain revisions written before the previous interruption.
        foreach (array_unique($retainedPathToItemId) as $itemId) {
            $revisionBatches[] = [$itemId];
        }

        foreach ($revisedBacklinks as $itemId) {
            $revisionBatches[] = [$itemId];
        }

        foreach ($revisionBatches as $position => $ids) {
            $this->chunks->run($source, $vault, 'vault revisions', $position + 1, fn () => $this->snapshots->writeRevisions($vault, $ids));
        }

        $unchangedItemIds = array_values(array_diff($preservedItems->map(static fn (Item $item): string => $item->id)->all(), $revisedBacklinks));
        if ($unchangedItemIds !== []) {
            if ($base === null || ($base->source_commits[$source->id] ?? null) !== $source->last_synced_commit) {
                throw new RuntimeException('The Git sync base is missing its published source commit. Retry the source sync.');
            }

            foreach (array_chunk($unchangedItemIds, SourceSyncChunkService::ITEM_LIMIT) as $position => $ids) {
                $this->chunks->run($source, $vault, 'unchanged vault memberships', $position + 1,
                    fn () => $this->snapshots->carryForwardMemberships($vault, $base, $ids));
            }
        }

        return $vault;
    }

    private function indexIssue(ItemData $item, string $message): ValidationIssueData
    {
        return new ValidationIssueData($item->hasPersonalData ? '[sensitive path]' : mb_scrub($item->path, 'UTF-8'), self::ITEM_INDEX_FAILED, $message);
    }

    /**
     * Check the index, including files retained by incremental sync. Product declarations
     * narrow reads at query time and never change the source's item memberships.
     *
     * @return list<ValidationIssueData>
     */
    private function unregisteredProductWarnings(Source $source): array
    {
        $products = ['fleet' => true, '' => true];
        foreach (Product::query()->useWritePdo()->whereHas('company', fn ($query) => $query
            ->where('organisation_id', $source->organisation_id)
            ->when($source->company_id !== null, fn ($query) => $query->whereKey($source->company_id)))
            ->select(['id', 'slug'])->cursor() as $product) {
            $products[$product->id] = $products[$product->slug] = true;
        }

        $issues = [];
        $items = Item::query()->useWritePdo()->where('source_id', $source->id)->whereNotNull('frontmatter->product')
            ->select(['id', 'path', 'frontmatter', 'personal_data_consent_id'])->lazyById();
        foreach ($items as $item) {
            $selector = $item->frontmatter['product'] ?? null;
            if ($selector === null || (is_string($selector) && isset($products[$selector]))) {
                continue;
            }

            $issues[] = new ValidationIssueData(
                path: $item->personal_data_consent_id === null ? $item->path : '[sensitive path]',
                code: 'unregistered_product',
                message: 'The product declaration must match a registered product slug or UUID in the source scope, or use fleet.',
                severity: 'warning',
            );
        }

        return $issues;
    }

    /**
     * @param  array<string, ItemIdentity>  $identities
     * @param  array<string, string>  $currentKeysByPath
     * @return list<list<string>>
     */
    private function pathGroups(array $identities, array $currentKeysByPath): array
    {
        $pathsByKey = [];
        foreach ($identities as $path => $identity) {
            if (isset($pathsByKey[$identity['key']])) {
                throw new RuntimeException('Each item in a source must have a unique stable_key.');
            }

            $pathsByKey[$identity['key']] = $path;
        }

        $neighbours = [];
        foreach ($identities as $path => $identity) {
            $occupant = $currentKeysByPath[IndexStringService::fitPath($path)] ?? null;
            if ($occupant !== null && $occupant !== $identity['key'] && isset($pathsByKey[$occupant])) {
                $neighbours[$path][] = $pathsByKey[$occupant];
                $neighbours[$pathsByKey[$occupant]][] = $path;
            }
        }

        $groups = [];
        $visited = [];
        foreach (array_keys($identities) as $path) {
            if (isset($visited[$path])) {
                continue;
            }

            $group = [];
            $pending = [$path];
            while ($pending !== []) {
                $member = array_pop($pending);
                if (! isset($visited[$member])) {
                    $visited[$member] = true;
                    $group[] = $member;
                    array_push($pending, ...($neighbours[$member] ?? []));
                }
            }

            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * @param  list<list<string>>  $groups
     * @param  array<string, array{bytes: int, rows: int}>  $weights
     * @return iterable<int, list<list<string>>>
     */
    private function indexBatches(array $groups, array $weights): iterable
    {
        $isMysql = DB::getDriverName() === 'mysql';
        $itemTarget = $isMysql ? self::MYSQL_INDEX_ITEM_TARGET : SourceSyncChunkService::ITEM_LIMIT;
        $rowTarget = $isMysql ? self::MYSQL_INDEX_ROW_TARGET : self::INDEX_ROW_LIMIT;
        $byteTarget = $isMysql ? self::MYSQL_INDEX_BYTE_TARGET : self::INDEX_BYTE_LIMIT;
        $batch = [];
        $items = $rows = $bytes = 0;
        foreach ($groups as $group) {
            $weight = $this->batchWeight($group, $weights);
            // Fulltext writes amplify the cost of each input row. An inseparable path swap still
            // uses one transaction, subject to the existing hard item/row/byte validation.
            if ($batch !== [] && ($items + count($group) > $itemTarget || $rows + $weight['rows'] > $rowTarget || $bytes + $weight['bytes'] > $byteTarget)) {
                yield $batch;
                $batch = [];
                $items = $rows = $bytes = 0;
            }

            $batch[] = $group;
            $items += count($group);
            $rows += $weight['rows'];
            $bytes += $weight['bytes'];
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, array{bytes: int, rows: int}>  $weights
     * @return array{bytes: int, rows: int}
     */
    private function batchWeight(array $paths, array $weights): array
    {
        $bytes = $rows = 0;
        foreach ($paths as $path) {
            $bytes += $weights[$path]['bytes'];
            $rows += $weights[$path]['rows'];
        }

        return ['bytes' => $bytes, 'rows' => $rows];
    }

    private function exceedsBatchLimit(int $items, int $rows, int $bytes): bool
    {
        return $items > SourceSyncChunkService::ITEM_LIMIT || $rows > self::INDEX_ROW_LIMIT || $bytes > self::INDEX_BYTE_LIMIT;
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, ItemData>  $items
     * @param  array<string, ItemIdentity>  $identities
     * @param  array<string, list<LinkEdgeData>>  $edgesByPath
     * @param  array<string, true>  $retainedPaths
     * @param  array<array-key, true>  $retainedKeys
     * @param  array<array-key, true>  $desiredKeys
     * @return array{items: array<string, string>, sections: int, links: array<string, array<string, LinkEdgeData>>}
     */
    private function upsertIndexBatch(Source $source, string $commit, VaultVersion $vault, string $readRoot, array $paths, array $items, array $identities, array $edgesByPath, array $retainedPaths, array $retainedKeys, array $desiredKeys, ?GitSourceSyncPlanData $plan): array
    {
        $this->sectionsToEmbed = [];
        $pathsByKey = [];
        foreach ($paths as $path) {
            $key = $identities[$path]['key'];
            $storedPath = IndexStringService::fitPath($path);
            if (isset($retainedPaths[$storedPath]) || isset($retainedKeys[$key])) {
                throw new ItemIndexException($path, $key, 'The item conflicts with a previous version kept after another item failed.');
            }

            $pathsByKey[$key] = $storedPath;
        }

        $occupants = Item::query()->where('source_id', $source->id)->whereIn('path', array_values($pathsByKey))->get(['id', 'stable_key', 'path']);
        $staleOccupants = $occupants->reject(static fn (Item $item): bool => isset($desiredKeys[$item->stable_key]) || isset($retainedKeys[$item->stable_key]) || isset($retainedPaths[$item->path]));
        $this->removeItems($vault, array_values($staleOccupants->map(static fn (Item $item): string => $item->id)->all()));
        $previousPaths = $this->vacateMovedPaths($source, $pathsByKey, $vault);
        $sections = 0;
        $pathToItemId = [];
        $links = [];
        foreach ($paths as $path) {
            $itemData = $items[$path];
            $identity = $identities[$path];
            try {
                if ($itemData->adapter === 'asset' && $itemData->hasPersonalData) {
                    $this->assets->store($source->organisation_id, rtrim($readRoot, '/').'/'.$itemData->path, $this->assetHash($itemData), $source->id);
                }

                $item = $this->upsertItem($source, $itemData, $commit, $identity['key'], $identity['hash'], $plan);
                $pathToItemId[$path] = $item->id;
                $sections += $this->upsertItemContents($source, $vault, $itemData, $item, $previousPaths[$item->id] ?? null);
                $links[$path] = $this->writeLinks($source, $item, $edgesByPath[$path] ?? [], $plan !== null);
            } catch (QueryException|JsonException|JsonEncodingException $exception) {
                throw ItemIndexException::forFailure($path, $identity['key'], $exception);
            }
        }

        return ['items' => $pathToItemId, 'sections' => $sections, 'links' => $links];
    }

    private function upsertItemContents(Source $source, VaultVersion $vault, ItemData $itemData, Item $item, ?string $previousPath): int
    {
        // MySQL/MariaDB JSON columns often report frontmatter dirty after a no-op
        // round-trip; compare the decoded value so unchanged items stay quiet.
        $isItemChanged = $item->wasChanged(['content_hash', 'title', 'summary', 'area', 'visibility', 'status', 'superseded_by', 'trust_level', 'personal_data_consent_id'])
            || ($item->wasChanged('frontmatter')
                && json_encode($item->getOriginal('frontmatter')) !== json_encode($item->frontmatter));
        ['count' => $sectionCount, 'changed_anchors' => $changedAnchors] = $this->searchIndex
            ->batchSections($item->id, fn (): array => $this->upsertSections($source, $item, $itemData->sections));

        if ($item->wasRecentlyCreated) {
            $this->recordChange($vault, $item, ItemChangeKindEnum::Created, null);
        } elseif ($previousPath !== null) {
            $this->recordChange($vault, $item, ItemChangeKindEnum::Moved, $changedAnchors, $previousPath);
        } elseif ($isItemChanged || $changedAnchors !== []) {
            $this->recordChange($vault, $item, ItemChangeKindEnum::Updated, $changedAnchors);
        }

        $this->upsertTables($source, $item, $itemData->tables);

        return $sectionCount;
    }

    /**
     * Keyless files keep their identity on an unambiguous exact-content move. Edited moves require
     * an explicit key. A live path or explicit key always takes priority over inference.
     *
     * @param  Collection<string, Item>  $current
     * @param  array<string, ItemData>  $items
     * @param  array<array-key, true>  $retainedKeys
     * @return array<string, ItemIdentity>
     */
    private function identities(Collection $current, array $items, array $retainedKeys): array
    {
        $identities = [];
        $unmatchedByHash = [];
        $claimedKeys = $retainedKeys;

        foreach ($items as $item) {
            if (isset($identities[$item->path])) {
                throw new RuntimeException('Each item in a source must have a unique path.');
            }

            try {
                $hash = $this->identityHash($item);
            } catch (JsonException $exception) {
                throw ItemIndexException::forFailure($item->path, null, $exception);
            }

            $existing = $current->get(IndexStringService::fitPath($item->path));
            $key = $hash !== null && $existing?->identity_hash !== null ? $existing->stable_key : IndexStringService::fit($item->stableKey);
            $identities[$item->path] = ['key' => $key, 'hash' => $hash];

            if ($hash !== null && $existing === null) {
                $unmatchedByHash[$hash][] = $item->path;
            } else {
                $claimedKeys[$key] = true;
            }
        }

        $seenPaths = array_fill_keys(array_map(IndexStringService::fitPath(...), array_keys($identities)), true);
        $missingByHash = $current->reject(fn (Item $item): bool => $item->identity_hash === null
                || isset($seenPaths[$item->path]) || isset($claimedKeys[$item->stable_key]))->groupBy('identity_hash');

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
                    $suffix = '~'.Str::uuid7();
                    $key = mb_substr($key, 0, IndexStringService::STRING_LIMIT - strlen($suffix), 'UTF-8').$suffix;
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
     * @param  list<string>  $itemIds
     */
    private function removeItems(VaultVersion $vault, array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }

        $this->searchIndex->deleteByItemIds($itemIds);
        foreach (Item::query()->whereIn('id', $itemIds)->get() as $item) {
            $this->recordChange($vault, $item, ItemChangeKindEnum::Removed, null);
        }

        DB::table('vault_version_items')->where('vault_version_id', $vault->id)->whereIn('item_id', $itemIds)->delete();
        Item::query()->whereIn('id', $itemIds)->delete();
        WithdrawUnsupportedGapDraftsAction::afterRemoval();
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

        foreach (Item::query()->where('source_id', $source->id)->whereIn('stable_key', array_map('strval', array_keys($pathsByKey)))->get() as $item) {
            if (($pathsByKey[$item->stable_key] ?? null) === $item->path) {
                continue;
            }

            $previousPaths[$item->id] = $item->path;
            ItemAlias::query()->updateOrCreate([
                'item_id' => $item->id,
                'path' => $item->path,
                'vault_version_id' => $vault->id,
            ], [
                'source_id' => $source->id,
                'organisation_id' => $item->organisation_id,
                'company_id' => $item->company_id,
                'product_id' => $item->product_id,
                'area' => $item->area,
                'visibility' => $item->visibility->value,
                'personal_data_consent_id' => $item->personal_data_consent_id,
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

    private function upsertItem(Source $source, ItemData $itemData, string $commit, string $stableKey, ?string $identityHash, ?GitSourceSyncPlanData $plan): Item
    {
        $item = Item::query()->firstOrNew([
            'source_id' => $source->id,
            'stable_key' => $stableKey,
        ]);
        $supersededBy = $itemData->frontmatter['superseded_by'] ?? null;
        $attributes = [
            'organisation_id' => $source->organisation_id,
            'company_id' => $source->company_id,
            'product_id' => $source->product_id,
            'path' => IndexStringService::fitPath($itemData->path),
            'type' => IndexStringService::fit($itemData->type),
            'area' => IndexStringService::fit($itemData->area),
            'title' => IndexStringService::fit($itemData->title),
            'summary' => IndexStringService::fitText($itemData->summary),
            'visibility' => $itemData->hasPersonalData
                ? VisibilityEnum::Restricted
                : $source->default_visibility->effectiveFor($itemData->declaredVisibility),
            'declared_visibility' => $itemData->declaredVisibility?->value,
            'personal_data_consent_id' => $itemData->hasPersonalData ? $source->personal_data_consent_id : null,
            'trust_level' => $itemData->hasHiddenMarkup ? $source->trust_level->cappedBy(TrustLevelEnum::Reference) : $source->trust_level,
            'severity' => $itemData->applicability?->severity,
            'applies_to' => $itemData->applicability?->conditions,
            'commit' => IndexStringService::fit($itemData->citation->commit ?? $commit),
            // An asset changes with its bytes, not with its description (#311).
            'content_hash' => $itemData->sourceContentHash ?? hash('sha256', $itemData->path."\n".($itemData->adapter === 'asset' ? $this->assetHash($itemData) : $itemData->body)),
            'identity_hash' => $identityHash,
            'git_path' => $plan !== null ? $itemData->citation->path : null,
            'git_blob_sha' => $plan?->blobs[$itemData->citation->path] ?? null,
            'git_sidecar_sha' => $plan !== null ? GitSourceSyncPlanData::sidecarSha($plan->blobs, $itemData->citation->path) : null,
            'git_link_keys' => $plan !== null ? $this->gitLinks->keys($itemData) : null,
            'token_estimate' => $itemData->tokenEstimate(),
            'frontmatter' => ($itemData->tags === [] ? $itemData->frontmatter : [...$itemData->frontmatter, Item::TAGS_KEY => $itemData->tags]) ?: null,
            'decision_date' => $itemData->decisionDate,
            'effective_date' => $itemData->effectiveDate,
            'review_date' => $itemData->reviewDate,
            'resolution_key' => $itemData->resolutionKey === null ? null : IndexStringService::fit($itemData->resolutionKey),
            'status' => ItemStatusEnum::fromFrontmatter($itemData->frontmatter),
            'superseded_by' => is_string($supersededBy) && trim($supersededBy) !== ''
                ? IndexStringService::fit(trim($supersededBy))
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
            $anchor = IndexStringService::fit($section->anchor);
            $identity = ['item_id' => $item->id, 'anchor' => $anchor];
            $attributes = [
                'organisation_id' => $source->organisation_id,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
                'heading' => IndexStringService::fit($section->heading),
                'level' => $section->level,
                'position' => $section->position,
                'body' => $section->body,
                'markdown' => $section->markdown === '' ? null : IndexStringService::fitText($section->markdown),
                'token_estimate' => $section->tokenEstimate(),
                'blocks' => $section->blocks === [] ? null : array_map(
                    static fn ($block): array => $block->toArray(),
                    $section->blocks,
                ),
            ];
            if ($item->wasRecentlyCreated) {
                // The new item has no previous sections. Leave equality and duplicate
                // detection to the unique key, just as on an ordinary upsert.
                $stored = ItemSection::query()->createOrFirst($identity, $attributes);
                if (! $stored->wasRecentlyCreated) {
                    $stored->fill($attributes)->save();
                }
            } else {
                $stored = ItemSection::query()->updateOrCreate($identity, $attributes);
            }
            // New or changed text needs a fresh embedding (#226); unchanged sections keep theirs.
            if (! $item->hasPersonalData() && ($stored->wasRecentlyCreated || $stored->wasChanged(['heading', 'body']))) {
                $this->sectionsToEmbed[] = $stored->id;
            }

            if ($stored->wasRecentlyCreated || $stored->wasChanged(['heading', 'body', 'markdown'])) {
                $changedAnchors[] = $anchor;
            }

            $seenAnchors[] = $anchor;
            $count++;
        }

        if ($item->wasRecentlyCreated) {
            return ['count' => $count, 'changed_anchors' => $changedAnchors];
        }

        $removedSections = ItemSection::query()->where('item_id', $item->id);

        if ($seenAnchors !== []) {
            $removedSections->whereNotIn('anchor', $seenAnchors);
        }

        foreach ($removedSections->pluck('anchor')->all() as $removedAnchor) {
            $changedAnchors[] = (string) $removedAnchor;
        }

        if ($removedSections->delete() > 0) {
            $this->searchIndex->refreshAfterSectionDeletes($item->id);
        }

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
                'table_key' => IndexStringService::fit($tableData->tableKey),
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
     * Lower-cased names a link may use for an item (#242): its title, stable key, file name
     * without `.md` and aliases. Wiki links usually name the title (`[[Knowledge Base]]`), which the file name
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

            foreach ($this->gitLinks->keys($itemData) as $key) {
                $keysToItemId[$key] ??= $itemId;
            }
        }

        return $keysToItemId;
    }

    /**
     * Validate outbound links in the item transaction. Targets may belong to a later batch, so
     * resolve their foreign keys after all successful items and retained paths are known.
     *
     * @param  list<LinkEdgeData>  $edges
     * @return array<string, LinkEdgeData>
     */
    private function writeLinks(Source $source, Item $item, array $edges, bool $isGit): array
    {
        $existing = ItemLink::query()->where('from_item_id', $item->id);
        if ($isGit) {
            $stored = $existing->get(['id', 'raw_target', 'target', 'relation', 'origin'])->keyBy(
                static fn (ItemLink $link): string => serialize([$link->raw_target ?? $link->target, $link->relation, $link->origin]),
            );
        } else {
            $existing->delete();
            $stored = collect();
        }

        $links = [];

        foreach ($edges as $edge) {
            $key = serialize([$edge->target, $edge->relation, $edge->origin->value]);
            $link = $stored->pull($key) ?? ItemLink::query()->create([
                'from_item_id' => $item->id,
                'organisation_id' => $source->organisation_id,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
                'target' => IndexStringService::fit($edge->target),
                'raw_target' => $isGit && IndexStringService::fit($edge->target) !== $edge->target ? $edge->target : null,
                'relation' => $edge->relation,
                'origin' => $edge->origin->value,
            ]);
            $links[$link->id] = $edge;
        }

        if ($stored->isNotEmpty()) {
            $existing->whereIn('id', $stored->pluck('id')->all())->delete();
        }

        return $links;
    }

    /**
     * @param  array<string, string>  $pathToItemId
     * @param  array<string, string>  $retainedPathToItemId
     * @param  array<string, array<string, LinkEdgeData>>  $linksByPath
     */
    private function resolveLinks(Source $source, VaultVersion $vault, BrainRepositoryData $repo, array $pathToItemId, array $retainedPathToItemId, array $linksByPath): void
    {
        if ($linksByPath === []) {
            return;
        }

        $aliases = [];
        $aliasSequences = [];
        $aliasRows = DB::table('item_aliases')->useWritePdo()->join('items', 'items.id', '=', 'item_aliases.item_id')
            ->join('vault_versions', 'vault_versions.id', '=', 'item_aliases.vault_version_id')
            ->where('items.source_id', $source->id)
            ->select(['item_aliases.id', 'item_aliases.path', 'item_aliases.item_id', 'vault_versions.sequence'])
            ->lazyById(self::SNAPSHOT_BATCH_SIZE, 'item_aliases.id', 'id');

        foreach ($aliasRows as $alias) {
            $sequence = $alias->sequence ?? PHP_INT_MAX;
            if ($sequence >= ($aliasSequences[$alias->path] ?? 0)) {
                $aliasSequences[$alias->path] = $sequence;
                $aliases[$alias->path] = $alias->item_id;
            }
        }

        $targetPaths = $pathToItemId + $retainedPathToItemId + $aliases;
        $keysToItemId = $this->linkKeysToItemId($repo, $pathToItemId);
        $pending = [];
        foreach ($linksByPath as $edges) {
            foreach ($edges as $id => $edge) {
                $relativePath = GitSourceLinkService::pathRelativeTo($edge->fromPath, $edge->target);
                $toId = ($relativePath !== null ? ($targetPaths[$relativePath] ?? $targetPaths[IndexStringService::fitPath($relativePath)] ?? null) : null)
                    ?? $this->resolveLinkTarget($edge->target, $targetPaths, $keysToItemId);

                if ($toId !== null) {
                    $pending[$toId][] = $id;
                }
            }
        }

        $updates = [];
        foreach ($pending as $targetId => $linkIds) {
            foreach (array_chunk($linkIds, self::SNAPSHOT_BATCH_SIZE) as $batch) {
                $updates[] = [$targetId, $batch];
            }
        }

        foreach (array_chunk($updates, SourceSyncChunkService::ITEM_LIMIT) as $position => $batch) {
            $this->chunks->run($source, $vault, 'link resolution', $position + 1, function () use ($batch): void {
                foreach ($batch as [$targetId, $linkIds]) {
                    ItemLink::query()->whereIn('id', $linkIds)->toBase()->update(['to_item_id' => $targetId]);
                }
            });
        }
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
        $normalized = GitSourceLinkService::normalizedTarget($target);

        if ($normalized === '') {
            return null;
        }

        if (isset($pathToItemId[$normalized])) {
            return $pathToItemId[$normalized];
        }

        $storedPath = IndexStringService::fitPath($normalized);
        if (isset($pathToItemId[$storedPath])) {
            return $pathToItemId[$storedPath];
        }

        foreach ($pathToItemId as $path => $id) {
            if ($path === $normalized.'.md' || str_ends_with($path, '/'.$normalized)) {
                return $id;
            }
        }

        $key = mb_strtolower(preg_replace('/\.md$/i', '', $normalized) ?? $normalized);

        return GitSourceLinkService::named($key, $keysToItemId);
    }

    /**
     * The SHA-256 of an asset item's bytes, as the reader recorded it (#311).
     */
    private function assetHash(ItemData $itemData): string
    {
        $asset = $itemData->frontmatter['asset'] ?? null;

        return is_array($asset) && is_string($asset['sha256'] ?? null) ? $asset['sha256'] : '';
    }
}
