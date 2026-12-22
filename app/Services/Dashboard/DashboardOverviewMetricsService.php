<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalStatusEnum;
use App\Http\Resources\ActivityLogResource;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityLogQueryService;
use App\Services\BrainKeysService;
use App\Services\BrainMapService;
use App\Services\BrainSourcesService;
use App\Services\ProposalQueryService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers and short lists of the dashboard overview, always inside the signed-in user's
 * perimeter: the same item ACL as the brain screens, so the dashboard never counts what the
 * user could not open. Keys and activity are owner-only, like their own pages.
 *
 * Bound scoped so one HTTP request reuses a single authorised item-id set across the overview
 * sections instead of repeating `withinPerimeter` for each aggregation.
 *
 * Shaped after externa-core `DashboardOverviewMetricsService`; the domain is Instituta's.
 */
final class DashboardOverviewMetricsService
{
    /** Rows in each short list (proposals, activity). */
    private const int RECENT_LIMIT = 5;

    /** An active key expiring within this many days counts as "expiring soon". */
    private const int KEY_EXPIRY_WARNING_DAYS = 30;

    /** @var array<string, Collection<int, string>> */
    private array $authorisedItemIdsByPerimeter = [];

    public function __construct(
        private readonly BrainMapService $map,
        private readonly BrainSourcesService $sources,
        private readonly ProposalQueryService $proposals,
        private readonly BrainKeysService $keys,
        private readonly ActivityLogQueryService $activity,
    ) {}

    /**
     * Every overview block for one deferred Inertia load (one authorised id set).
     *
     * @return array{
     *     contentStats: array{items_count: int, sections_count: int, links_count: int, areas_covered: int, areas_total: int},
     *     areaCounts: list<array{area: string, count: int}>,
     *     sources: list<array{id: string, name: string, provider: string, sync_status: string, last_synced_at: string|null, items_count: int}>,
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
        $itemIds = $this->authorisedItemIds($perimeter);
        $areas = $this->areas($perimeter);

        return [
            'items_count' => $itemIds->count(),
            'sections_count' => (int) $itemIds->chunk(BrainMapService::ITEM_ID_BATCH_SIZE)
                ->sum(fn (Collection $ids): int => ItemSection::query()->whereIn('item_id', $ids)->count()),
            'links_count' => (int) $itemIds->chunk(BrainMapService::ITEM_ID_BATCH_SIZE)
                ->sum(fn (Collection $ids): int => ItemLink::query()->whereIn('from_item_id', $ids)->count()),
            'areas_covered' => count(array_filter($areas, fn (array $area): bool => ! $area['empty'])),
            'areas_total' => count($areas),
        ];
    }

    /**
     * Areas that hold content, largest first (the empty ones are the map's gaps).
     *
     * @return list<array{area: string, count: int}>
     */
    public function areaCounts(PerimeterData $perimeter): array
    {
        $areas = array_values(array_filter(
            $this->areas($perimeter),
            fn (array $area): bool => ! $area['empty'],
        ));
        usort($areas, fn (array $left, array $right): int => $right['count'] <=> $left['count']);

        return array_map(fn (array $area): array => ['area' => $area['area'], 'count' => $area['count']], $areas);
    }

    /**
     * Sources with their sync state and how many perimeter items each one indexed.
     *
     * @return list<array{id: string, name: string, provider: string, sync_status: string, last_synced_at: string|null, items_count: int}>
     */
    public function sources(PerimeterData $perimeter): array
    {
        $itemIds = $this->authorisedItemIds($perimeter);
        $itemCountsBySourceId = [];

        foreach ($itemIds->chunk(BrainMapService::ITEM_ID_BATCH_SIZE) as $ids) {
            $counts = Item::query()->whereIn('id', $ids)
                ->select('source_id', DB::raw('count(*) as aggregate'))->groupBy('source_id')->pluck('aggregate', 'source_id');

            foreach ($counts as $sourceId => $aggregate) {
                $itemCountsBySourceId[$sourceId] = ($itemCountsBySourceId[$sourceId] ?? 0) + (int) $aggregate;
            }
        }

        return array_map(fn (array $source): array => [
            'id' => (string) $source['id'],
            'name' => (string) $source['name'],
            'provider' => (string) $source['provider'],
            'sync_status' => (string) $source['sync_status'],
            'last_synced_at' => is_string($source['last_synced_at']) ? $source['last_synced_at'] : null,
            'items_count' => (int) ($itemCountsBySourceId[$source['id']] ?? 0),
        ], $this->sources->list($perimeter));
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
        $listing = $this->keys->listFor($user);

        if (! $listing['is_owner']) {
            return null;
        }

        $expiryWarningEnd = $now->copy()->addDays(self::KEY_EXPIRY_WARNING_DAYS);
        $activeCount = 0;
        $expiringSoonCount = 0;

        foreach ($listing['keys'] as $key) {
            $expiresAt = is_string($key['expires_at']) ? Carbon::parse($key['expires_at']) : null;

            if ($key['revoked'] === true || ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($now))) {
                continue;
            }

            $activeCount++;

            if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($expiryWarningEnd)) {
                $expiringSoonCount++;
            }
        }

        return ['active_count' => $activeCount, 'expiring_soon_count' => $expiringSoonCount];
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
     * The database groups area names by the column's collation, so it must see every item at once.
     *
     * @return list<array{area: string, count: int, empty: bool}>
     */
    private function areas(PerimeterData $perimeter): array
    {
        return once(fn (): array => $this->map->areas($perimeter));
    }

    /**
     * @return Collection<int, string>
     */
    private function authorisedItemIds(PerimeterData $perimeter): Collection
    {
        $key = implode(':', [
            $perimeter->principalId,
            $perimeter->scopeType->value,
            $perimeter->scopeId,
            $perimeter->role->value,
            $perimeter->maxVisibility->value,
            implode(',', $perimeter->areas),
            implode(',', $perimeter->pathPrefixes),
        ]);

        return $this->authorisedItemIdsByPerimeter[$key] ??= Item::query()
            ->withinPerimeter($perimeter)
            ->pluck('id');
    }
}
