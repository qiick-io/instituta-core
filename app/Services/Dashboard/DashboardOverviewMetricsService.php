<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalStatusEnum;
use App\Http\Resources\ActivityLogResource;
use App\Models\BrainArea;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityLogQueryService;
use App\Services\BrainAreaService;
use App\Services\BrainKeysService;
use App\Services\BrainMapService;
use App\Services\BrainSourcesService;
use App\Services\ProposalQueryService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The numbers and short lists of the dashboard overview, always inside the signed-in user's
 * perimeter: the same item ACL as the brain screens, so the dashboard never counts what the
 * user could not open. Keys and activity are owner-only, like their own pages.
 *
 * Shaped after externa-core `DashboardOverviewMetricsService`; the domain is Instituta's.
 */
final class DashboardOverviewMetricsService
{
    /** Rows in each short list (proposals, activity). */
    private const int RECENT_LIMIT = 5;

    private const int SOURCE_LIMIT = 50;

    private const int AREA_LIMIT = 50;

    /** @var array<string, array{content: array{items_count: int, sections_count: int, links_count: int, areas_covered: int, areas_total: int}, areas: array<string, int>, sources: array<string, int>}> */
    private array $rollups = [];

    /** An active key expiring within this many days counts as "expiring soon". */
    private const int KEY_EXPIRY_WARNING_DAYS = 30;

    public function __construct(
        private readonly BrainAreaService $areaNames,
        private readonly BrainSourcesService $sources,
        private readonly ProposalQueryService $proposals,
        private readonly BrainKeysService $keys,
        private readonly ActivityLogQueryService $activity,
    ) {}

    /**
     * Every overview block for one deferred Inertia load.
     *
     * @return array{
     *     contentStats: array{items_count: int, sections_count: int, links_count: int, areas_covered: int, areas_total: int},
     *     areaCounts: list<array{area: string, name: string|null, count: int}>,
     *     sources: list<array{id: string, name: string, provider: string, sync_status: string, last_synced_at: string|null, items_count: int}>,
     *     sourcesTotal: int,
     *     proposals: array{open_count: int, recent: list<array{id: string, title: string|null, action: string, area: string|null, created_at: string|null}>},
     *     apiKeys: array{active_count: int, expiring_soon_count: int}|null,
     *     latestActivity: list<array<string, mixed>>|null
     * }
     */
    public function overview(PerimeterData $perimeter, User $user, CarbonInterface $now): array
    {
        return [
            'contentStats' => $this->contentStats($perimeter),
            'areaCounts' => $this->areaCounts($perimeter),
            'sources' => $this->sources($perimeter),
            'sourcesTotal' => $this->sources->visibleCount($perimeter),
            'proposals' => $this->openProposals($perimeter),
            'apiKeys' => $this->apiKeys($user, $now),
            'latestActivity' => $this->latestActivity($user),
        ];
    }

    /**
     * Indexed content in the perimeter.
     *
     * @return array{items_count: int, sections_count: int, links_count: int, areas_covered: int, areas_total: int}
     */
    public function contentStats(PerimeterData $perimeter): array
    {
        return $this->rollups($perimeter)['content'];
    }

    /**
     * Areas that hold content, largest first (the empty ones are the map's gaps).
     *
     * @return list<array{area: string, name: string|null, count: int}>
     */
    public function areaCounts(PerimeterData $perimeter): array
    {
        $counts = $this->rollups($perimeter)['areas'];
        $names = $this->areaNames->names($perimeter, array_map(strval(...), array_keys($counts)));
        $areas = [];
        foreach ($counts as $area => $count) {
            $areas[] = ['area' => (string) $area, 'name' => $names[$area] ?? null, 'count' => $count];
        }

        return $areas;
    }

    public function sourceCount(PerimeterData $perimeter): int
    {
        return $this->sources->visibleCount($perimeter);
    }

    /**
     * Sources with their sync state and how many perimeter items each one indexed.
     *
     * @return list<array{id: string, name: string, provider: string, sync_status: string, last_synced_at: string|null, items_count: int}>
     */
    public function sources(PerimeterData $perimeter): array
    {
        $itemCountsBySourceId = $this->rollups($perimeter)['sources'];
        $sources = $this->sources->list($perimeter, limit: self::SOURCE_LIMIT);

        return array_map(fn (array $source): array => [
            'id' => (string) $source['id'],
            'name' => (string) $source['name'],
            'provider' => (string) $source['provider'],
            'sync_status' => (string) $source['sync_status'],
            'last_synced_at' => is_string($source['last_synced_at']) ? $source['last_synced_at'] : null,
            'items_count' => (int) ($itemCountsBySourceId[$source['id']] ?? 0),
        ], $sources);
    }

    /**
     * Open write proposals waiting for a decision, newest first.
     *
     * @return array{open_count: int, recent: list<array{id: string, title: string|null, action: string, area: string|null, created_at: string|null}>}
     */
    public function openProposals(PerimeterData $perimeter): array
    {
        $recentProposals = $this->proposals
            ->modelsInPerimeter($perimeter, ProposalStatusEnum::Open, self::RECENT_LIMIT);

        return [
            'open_count' => $this->proposals->countInPerimeter($perimeter, ProposalStatusEnum::Open),
            'recent' => array_values($recentProposals
                ->map(fn (Proposal $proposal): array => [
                    'id' => $proposal->id,
                    'title' => $proposal->title,
                    'action' => $proposal->action->value,
                    'area' => $proposal->area,
                    'created_at' => $proposal->created_at?->toIso8601String(),
                ])
                ->all()),
        ];
    }

    /**
     * Active API keys of the user's principal, and how many expire soon. Null for non-owners,
     * who cannot see the keys page either.
     *
     * @return array{active_count: int, expiring_soon_count: int}|null
     */
    public function apiKeys(User $user, CarbonInterface $now): ?array
    {
        $keys = $this->keys->ownerKeys($user);
        if ($keys === null) {
            return null;
        }

        $active = $keys->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now));

        return [
            'active_count' => (clone $active)->count(),
            'expiring_soon_count' => $active->where('expires_at', '<=', $now->copy()->addDays(self::KEY_EXPIRY_WARNING_DAYS))->count(),
        ];
    }

    /**
     * The organisation's latest activity events. Null for non-owners, like the activity page.
     *
     * @return list<array<string, mixed>>|null
     */
    public function latestActivity(User $user): ?array
    {
        $organisationId = $this->activity->organisationIdForOwner($user);

        if ($organisationId === null) {
            return null;
        }

        $events = $this->activity
            ->filteredQuery($organisationId, [
                'search' => '',
                'user_ids' => [],
                'causer_id' => null,
                'event' => '',
                'log_name' => '',
                'date_from' => '',
                'date_to' => '',
                'subject_type' => '',
                'subject_id' => '',
            ])
            ->limit(self::RECENT_LIMIT)
            ->get();

        /** @var list<array<string, mixed>> $rows */
        $rows = ActivityLogResource::collection($events)->resolve();

        return $rows;
    }

    /**
     * Read the three content cards in one database statement. A concurrent sync can change the
     * authorised catalog between requests without mixing two catalog versions on one dashboard.
     *
     * @return array{content: array{items_count: int, sections_count: int, links_count: int, areas_covered: int, areas_total: int}, areas: array<string, int>, sources: array<string, int>}
     */
    private function rollups(PerimeterData $perimeter): array
    {
        $key = serialize($perimeter);
        if (isset($this->rollups[$key])) {
            return $this->rollups[$key];
        }

        $isPostgres = DB::getDriverName() === 'pgsql';
        // PostgreSQL would otherwise repeat the grant proof and its product joins for each item.
        $authorised = Item::query()->withinPerimeter($perimeter, shouldMaterializeKeys: $isPostgres)
            ->select('items.id', 'items.area', 'items.source_id')->toBase();
        $items = DB::table('authorised_items as items');
        $ids = (clone $items)->select('items.id');
        // Group by the database's area collation and keep the oldest spelling for display.
        $spelledAreas = (clone $items)->selectRaw('first_value(items.area) over (partition by items.area order by items.id) as area');
        $usedAreas = DB::query()->fromSub($spelledAreas, 'area_items')->select('area')->selectRaw('count(*) as total')->groupBy('area');
        $allAreas = DB::query()->fromSub(clone $usedAreas, 'used_areas')->select('area');
        if ($this->areaNames->canSeeAll($perimeter)) {
            $allAreas->union(BrainArea::query()->where('organisation_id', $perimeter->scopeId)->select('key'));
        }
        foreach (BrainMapService::AREAS as $area) {
            if ($perimeter->allowsArea($area)) {
                $allAreas->union(DB::query()->selectRaw('? as area', [$area]));
            }
        }

        $sourcePage = $this->sources->visibleSourceIds($perimeter)->orderBy('sources.name')->orderBy('sources.id')->limit(self::SOURCE_LIMIT);
        $sourceIds = DB::table('source_page')->select('id');
        $counts = DB::query()->selectRaw("'content' as kind, '' as bucket")
            ->selectSub((clone $items)->selectRaw('count(*)'), 'total')
            ->selectSub(ItemSection::query()->whereIn('item_id', clone $ids)->selectRaw('count(*)'), 'sections_count')
            ->selectSub(ItemLink::query()->whereIn('from_item_id', clone $ids)->selectRaw('count(*)'), 'links_count')
            ->selectSub(DB::query()->fromSub(clone $usedAreas, 'covered_areas')->selectRaw('count(*)'), 'areas_covered')
            ->selectSub(DB::query()->fromSub($allAreas, 'all_areas')->selectRaw('count(*)'), 'areas_total');
        $areaCounts = DB::query()->fromSub($usedAreas->orderByDesc('total')->orderBy('area')->limit(self::AREA_LIMIT), 'area_counts')
            ->selectRaw("'area', area, total, 0, 0, 0, 0");
        $sourceCounts = $items->whereIn('items.source_id', $sourceIds)->groupBy('items.source_id')
            ->selectRaw($isPostgres
                ? "'source', cast(items.source_id as text), count(*), 0, 0, 0, 0"
                : "'source', items.source_id, count(*), 0, 0, 0, 0");
        $rollups = $counts->unionAll($areaCounts)->unionAll($sourceCounts);
        $rows = collect(DB::selectFromWriteConnection(
            'with authorised_items as ('.$authorised->toSql().'), source_page as ('.$sourcePage->toSql().') '.$rollups->toSql(),
            [...$authorised->getBindings(), ...$sourcePage->getBindings(), ...$rollups->getBindings()],
        ));
        $content = $rows->firstWhere('kind', 'content') ?? throw new \LogicException('The dashboard content counts are missing.');

        return $this->rollups[$key] = [
            'content' => [
                'items_count' => (int) $content->total, 'sections_count' => (int) $content->sections_count,
                'links_count' => (int) $content->links_count, 'areas_covered' => (int) $content->areas_covered, 'areas_total' => (int) $content->areas_total,
            ],
            'areas' => $rows->where('kind', 'area')->sortBy([['total', 'desc'], ['bucket', 'asc']])->pluck('total', 'bucket')->map(static fn (mixed $total): int => (int) $total)->all(),
            'sources' => $rows->where('kind', 'source')->pluck('total', 'bucket')->map(static fn (mixed $total): int => (int) $total)->all(),
        ];
    }
}
