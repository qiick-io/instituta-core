<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\RewriteSourceScopeJob;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Sources list for the human UI inside the session perimeter. */
final class BrainSourcesService
{
    public const string FIRST_SYNC_SOURCE_SESSION_KEY = 'instituta.first_sync_source';

    private const int SOURCE_PAGE_SIZE = 64;

    /** Keep fingerprint inputs in their stored order and keep report JSON out of the sort. */
    private const array LIST_COLUMNS = [
        'id', 'organisation_id', 'company_id', 'product_id', 'scope_type', 'name',
        'provider', 'remote_url', 'local_path', 'ref', 'sync_interval_minutes', 'path', 'adapter',
        'default_visibility', 'trust_level', 'maximum_trust_level', 'is_shared', 'last_synced_commit',
        'sync_status', 'last_synced_at', 'updated_at', 'personal_data_consent_id',
        'connection_id', 'scope_rewrite_id', 'scope_rewrite_failed_reason',
    ];

    private const string DECLARED_TRUST_COLUMN = 'sources.last_sync_report->'.Source::DECLARED_TRUST_REPORT_KEY.' as '.Source::DECLARED_TRUST_REPORT_KEY;

    public function canView(Source $source, PerimeterData $perimeter): bool
    {
        return $this->directSources($perimeter)->whereKey($source->id)->value('id') !== null
            || app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true)
                ->where('source_id', $source->id)->value('id') !== null;
    }

    /**
     * A visible source does not grant access to all of its items. Apply the item perimeter
     * before searching and paginating so hidden files never contribute rows or totals.
     *
     * @return LengthAwarePaginator<int, Item>
     */
    public function items(Source $source, PerimeterData $perimeter, string $search, int $perPage): LengthAwarePaginator
    {
        return Item::query()
            ->withinPerimeter($perimeter)
            ->where('items.source_id', $source->id)
            ->when($search !== '', fn (Builder $items) => $items->where(
                fn (Builder $matchingItems) => $matchingItems
                    ->whereLike('items.title', '%'.$search.'%')
                    ->orWhereLike('items.path', '%'.$search.'%'),
            ))
            ->orderBy('items.path')
            ->orderBy('items.id')
            ->paginate($perPage, ['items.id', 'items.title', 'items.path'])
            ->withQueryString();
    }

    /**
     * Options are only sent to a user who can register a source in this scope.
     *
     * @return array<string, mixed>|null
     */
    public function creationOptions(?PerimeterData $perimeter): ?array
    {
        $actor = auth()->user();
        if (! $actor instanceof User || $perimeter === null || Gate::denies('create', [Source::class, $perimeter])) {
            return null;
        }

        $scopePicker = app(SourceScopeService::class)->options($perimeter, $actor);
        if ($scopePicker === null || $scopePicker['options'] === []) {
            return null;
        }

        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $organisation = $organisationId === null ? null : Organisation::query()->find($organisationId);

        return [
            'gitCredentials' => $organisation === null ? [] : app(GitCredentialsService::class)->optionsFor($organisation),
            'canManageGitCredentials' => Gate::allows(PermissionEnum::CanManageGitCredentials->value),
            'canRegisterLocal' => Gate::allows('registerLocal', Source::class),
            'canManageTrust' => Gate::allows('manageTrustInPerimeter', [Source::class, $perimeter]),
            'canManagePersonalData' => Gate::allows('managePersonalDataInPerimeter', [Source::class, $perimeter]),
            'canManageDisclosure' => Gate::allows('manageDisclosure', Source::class),
            'scopeType' => $perimeter->scopeType->value,
            'allowedHosts' => app(GitAllowedHostService::class)->allowedHosts(),
            'scopePicker' => $scopePicker,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function connections(PerimeterData $perimeter): array
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $organisation = $organisationId === null ? null : Organisation::query()->find($organisationId);

        return $organisation === null ? [] : app(GitCredentialsService::class)->listFor($organisation);
    }

    /** A registered source counts before it indexes its first item. */
    public function hasSources(?PerimeterData $perimeter): bool
    {
        return $perimeter !== null && (
            $this->directSources($perimeter)->value('sources.id') !== null
            || Item::query()->withinPerimeter($perimeter)->value('source_id') !== null
        );
    }

    /**
     * Recheck scope on every read because the session can switch to another brain.
     *
     * @return array<string, mixed>|null
     */
    public function firstSync(?PerimeterData $perimeter, mixed $sourceId): ?array
    {
        if ($perimeter === null || ! is_string($sourceId)) {
            return null;
        }

        $source = $this->directSources($perimeter)->whereKey($sourceId)->first();
        if ($source === null) {
            return null;
        }

        $mayReadProgress = app(BrainPerimeterQueryService::class)->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ);
        $items = Item::query()->useWritePdo()->withinPerimeter($perimeter)->where('source_id', $source->id);
        $isReady = $source->sync_status === SyncStatusEnum::Ok;
        $progress = $source->sync_status === SyncStatusEnum::Syncing && $mayReadProgress
            ? app(SourceSyncProgressService::class)->read($source)
            : ['indexed' => null, 'total' => null];
        $firstItem = $isReady ? (clone $items)->orderBy('path')->value('stable_key') : null;
        $move = $this->moveStatus($source);

        return [
            'id' => $source->id,
            'name' => $source->name,
            'status' => ($move['status'] ?? $source->sync_status)->value,
            ...$progress,
            'itemCount' => $isReady ? $items->count() : null,
            'firstItem' => $firstItem,
            'canManage' => Gate::allows('update', $source),
            'reason' => $mayReadProgress ? ($move['reason'] ?? $source->last_sync_report['reason'] ?? null) : null,
        ];
    }

    /**
     * Source policy state for REST and MCP. Locations and confirmation fingerprints stay in the web UI.
     *
     * @return list<array{id: string, name: string, maximum_trust_level: string, declared_trust_level: string|null, trust_level: string, allows_personal_data: bool}>
     */
    public function contractState(PerimeterData $perimeter): array
    {
        $trust = app(SourceTrustService::class);

        $labels = app(SessionPerimeterService::class);
        $sources = app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'scope_type', 'organisation_id', 'company_id', 'product_id', 'maximum_trust_level', self::DECLARED_TRUST_COLUMN, 'trust_level', 'personal_data_consent_id'])
            ->map(static function (Source $source) use ($trust, $labels): array {
                $scopeName = $labels->labelForScope($source->scope_type, $source->scopeId());

                return [
                    'id' => $source->id,
                    'name' => $source->name,
                    'scope_type' => $source->scope_type->value,
                    'scope_name' => $scopeName ?? $source->scopeId(),
                    ...$trust->state($source),
                    'allows_personal_data' => $source->personal_data_consent_id !== null,
                ];
            })->all();

        return array_values($sources);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(PerimeterData $perimeter, bool $canManageSourceTrust = false, bool $canManageSourcePersonalData = false, ?int $limit = null): array
    {
        $perimeters = app(BrainPerimeterQueryService::class);
        $canReadReports = $perimeters->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ);
        $directSources = $this->directSources($perimeter)->select('sources.id');
        $visibleSources = $this->visibleSources($perimeter, $directSources);
        $pageQuery = (clone $visibleSources)->select('sources.id', 'sources.name')
            ->orderBy('name')->orderBy('id')
            ->when($limit !== null, static fn (Builder $query) => $query->limit($limit));
        $metadataQuery = $visibleSources->select(self::LIST_COLUMNS)
            ->addSelect(self::DECLARED_TRUST_COLUMN)
            ->selectSub(Source::query()->fromSub(clone $directSources, 'direct_sources')->select('direct_sources.id')
                ->whereColumn('direct_sources.id', 'sources.id'), 'authorized_source_id')
            ->selectSub(app(SourceWebhookService::class)->activeChannels()->select('id')
                ->whereColumn('connector_channels.organisation_id', 'sources.organisation_id')
                ->whereColumn('connector_channels.source_id', 'sources.id')->limit(1), 'webhook_channel_id');

        $rows = [];
        $pageQuery->chunk(self::SOURCE_PAGE_SIZE, function ($page) use ($metadataQuery, $directSources, $canReadReports, $canManageSourceTrust, $canManageSourcePersonalData, $perimeter, &$rows): void {
            $metadata = (clone $metadataQuery)->whereKey($page->modelKeys())->get()->keyBy('id');
            $sources = $page->map(static fn (Source $source): ?Source => $metadata->get($source->id))
                ->filter();
            $directIds = $sources->filter(static fn (Source $source): bool => $source->getAttribute('authorized_source_id') !== null)
                ->map(static fn (Source $source): string => $source->id)->all();
            $reports = $canReadReports && $directIds !== []
                ? (clone $directSources)->whereKey($directIds)->select('id', 'last_sync_report')->get()->keyBy('id')
                : collect();
            array_push($rows, ...$this->sourceRows(array_values($sources->all()), $reports, $perimeter, $canManageSourceTrust, $canManageSourcePersonalData));
        });

        return $rows;
    }

    /** @return Builder<Source> Source IDs in the order of the repository listing. */
    public function visibleSourceIds(PerimeterData $perimeter): Builder
    {
        return $this->visibleSources($perimeter, $this->directSources($perimeter)->select('sources.id'))->select('sources.id');
    }

    /** The count uses the same visibility gates as the source list. */
    public function visibleCount(PerimeterData $perimeter): int
    {
        return $this->visibleSourceIds($perimeter)->count();
    }

    /**
     * @param  list<Source>  $sources
     * @param  Collection<string, Source>  $reports
     * @return list<array{
     *     id: string,
     *     name: string,
     *     provider: string,
     *     sync_status: string,
     *     last_synced_commit: string|null,
     *     last_synced_at: string|null,
     *     last_sync_report: array<string, mixed>|null,
     *     scope_type: string,
     *     move_from_scope_id: string|null,
     *     trust_configuration: string|null,
     *     allows_personal_data: bool|null,
     *     personal_data_configuration: string|null,
     *     trust_level: string,
     *     maximum_trust_level: string,
     *     declared_trust_level: string|null,
     *     trust_request: array{id: string, trust_level: string|null}|null,
     *     personal_data_request: array{id: string, allows_personal_data: bool}|null
     * }>
     */
    private function sourceRows(array $sources, Collection $reports, PerimeterData $perimeter, bool $canManageSourceTrust, bool $canManageSourcePersonalData): array
    {
        $trust = app(SourceTrustService::class);
        // Requests from API keys are shown only to the people who can confirm them.
        $requests = $canManageSourceTrust || $canManageSourcePersonalData
            ? SourcePolicyRequest::query()->with('apiKey.principal')->whereIn('source_id', array_map(static fn (Source $source): string => $source->id, $sources))
                ->whereIn('kind', [SourcePolicyRequest::KIND_TRUST, SourcePolicyRequest::KIND_PERSONAL_DATA])->get()
            : collect();
        $pending = static fn (Source $source, string $kind): ?SourcePolicyRequest => $requests->first(
            static fn (SourcePolicyRequest $request): bool => $request->kind === $kind && $request->isEligibleFor($source),
        );

        $rows = [];
        foreach ($sources as $source) {
            $canReadSource = $source->getAttribute('authorized_source_id') !== null;
            $move = $this->moveStatus($source);
            $report = $move === null ? $reports->get($source->id)?->last_sync_report : [
                'reason' => $move['reason'],
                'message' => $move['message'],
            ];
            $rows[] = [
                'id' => $source->id,
                'name' => $source->name,
                'provider' => $source->provider->value,
                'sync_status' => ($move['status'] ?? $source->sync_status)->value,
                'last_synced_commit' => $source->last_synced_commit,
                'last_synced_at' => $source->last_synced_at?->toIso8601String(),
                // The report covers the whole source (counts, skipped paths): not for a perimeter limited to some areas (#334).
                'last_sync_report' => $reports->has($source->id) ? $report : null,
                'scope_type' => $source->scope_type->value,
                'move_from_scope_id' => $canReadSource && Gate::allows('move', [$source, $perimeter]) ? $source->scopeId() : null,
                'remote_url' => $canReadSource ? $source->remote_url : null,
                'local_path' => $canReadSource ? $source->local_path : null,
                'ref' => $source->ref,
                'path' => $canReadSource ? $source->path : null,
                'adapter' => $source->adapter->value,
                'default_visibility' => $source->default_visibility->value,
                'is_shared' => $source->is_shared,
                'sync_interval_minutes' => $source->sync_interval_minutes,
                'has_webhook' => $source->getAttribute('webhook_channel_id') !== null,
                'git_credential_id' => $canReadSource ? $source->connection_id : null,
                ...$trust->state($source),
                'trust_configuration' => $canReadSource && $canManageSourceTrust ? $source->trustConfigurationFingerprint() : null,
                'allows_personal_data' => $canReadSource ? $source->personal_data_consent_id !== null : null,
                'personal_data_configuration' => $canReadSource && $canManageSourcePersonalData ? $source->personalDataConfigurationFingerprint() : null,
                'trust_request' => $canReadSource && $canManageSourceTrust && ($request = $pending($source, SourcePolicyRequest::KIND_TRUST)) !== null
                    ? ['id' => $request->id, 'trust_level' => $request->trust_level?->value]
                    : null,
                'personal_data_request' => $canReadSource && $canManageSourcePersonalData && ($request = $pending($source, SourcePolicyRequest::KIND_PERSONAL_DATA)) !== null
                    ? ['id' => $request->id, 'allows_personal_data' => (bool) $request->allows_personal_data]
                    : null,
            ];
        }

        return $rows;
    }

    /** @return array{status: SyncStatusEnum, reason: string, message: string}|null */
    private function moveStatus(Source $source): ?array
    {
        if ($source->scope_rewrite_id === null) {
            return null;
        }

        if ($source->scope_rewrite_failed_reason !== null) {
            return [
                'status' => SyncStatusEnum::Failed,
                'reason' => $source->scope_rewrite_failed_reason,
                'message' => __('sources.move_failed'),
            ];
        }

        if ($source->updated_at?->lessThanOrEqualTo(now()->subSeconds(RewriteSourceScopeJob::STALE_AFTER_SECONDS))) {
            return [
                'status' => SyncStatusEnum::Restarting,
                'reason' => 'move_stalled',
                'message' => __('sources.move_stalled'),
            ];
        }

        return ['status' => SyncStatusEnum::Queued, 'reason' => 'source_moving', 'message' => __('sources.move_queued')];
    }

    /**
     * @param  Builder<Source>  $directSources
     * @return Builder<Source>
     */
    private function visibleSources(PerimeterData $perimeter, Builder $directSources): Builder
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $sources = Source::query()->useWritePdo()->where('sources.organisation_id', $organisationId);
        $itemProof = app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true)
            ->selectRaw('1')->whereColumn('items.source_id', 'sources.id')->limit(1);

        // A source is visible as soon as one indexed item proves access.
        return $sources->where(fn (Builder $visible) => $visible->whereIn('sources.id', $directSources)
            ->orWhere(function (Builder $inherited) use ($perimeter, $itemProof): void {
                if ($perimeter->scopeType === ScopeTypeEnum::Product) {
                    // Reject disjoint product-only sources using the covering index before the grant proof.
                    // A pending move or sharing can project different coordinates from the stored item.
                    $compatibleItems = DB::table('items as source_items')->selectRaw('1')
                        ->whereColumn('source_items.source_id', 'sources.id');
                    $productItems = (clone $compatibleItems)->where('source_items.product_id', $perimeter->scopeId);
                    $parentItems = $compatibleItems->whereNull('source_items.product_id');
                    $inherited->where(fn (Builder $possible) => $possible->where('sources.is_shared', true)
                        ->orWhereNotNull('sources.scope_rewrite_id')->orWhereExists($productItems)->orWhereExists($parentItems));
                }

                $inherited->whereExists($itemProof->toBase());
            }));
    }

    /** @return Builder<Source> */
    private function directSources(PerimeterData $perimeter): Builder
    {
        return app(BrainPerimeterQueryService::class)->restrict(Source::query()->useWritePdo(), $perimeter);
    }
}
