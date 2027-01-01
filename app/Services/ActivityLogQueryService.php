<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

/**
 * Owner-scoped activity log listing with filters.
 */
final class ActivityLogQueryService
{
    public function __construct(private readonly PendingErasureMaskService $erasures) {}

    /**
     * @return list<string>
     */
    public function logNames(): array
    {
        return ['default', 'auth', 'settings', 'keys', 'ingest', 'sync', 'security', 'tenancy', 'brain', 'ai'];
    }

    public function organisationIdForOwner(User $user): ?string
    {
        $clients = app(BrainClientsService::class);
        $organisationId = $clients->ownerOrganisationIdFor($user);

        if ($organisationId === null) {
            return null;
        }

        $perimeter = $clients->ownerPerimeter($user, $organisationId);

        return $perimeter !== null && app(BrainPerimeterQueryService::class)->allowsUnrestrictedScope(
            $perimeter, BrainResourceRegistryService::MANAGE,
        ) ? $organisationId : null;
    }

    /**
     * @return array{
     *     search: string,
     *     user_ids: list<int>,
     *     causer_id: int|null,
     *     event: string,
     *     log_name: string,
     *     date_from: string,
     *     date_to: string,
     *     subject_type: string,
     *     subject_id: string
     * }
     */
    public function resolvedFilters(Request $request): array
    {
        $search = trim($request->string('search')->toString());
        $event = $request->string('event')->toString();
        $logName = $request->string('log_name')->toString();
        $dateFrom = $request->string('date_from')->toString();
        $dateTo = $request->string('date_to')->toString();
        $subjectType = $request->string('subject_type')->trim()->toString();
        $subjectId = $request->string('subject_id')->trim()->toString();
        $userIds = $this->userIdsFromRequest($request);

        return [
            'search' => $search,
            'user_ids' => $userIds,
            // Kept for deep links and older clients that still send a single causer_id.
            'causer_id' => count($userIds) === 1 ? $userIds[0] : null,
            'event' => FilterableActivityEventsService::isValid($event) ? $event : '',
            'log_name' => in_array($logName, $this->logNames(), true) ? $logName : '',
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ];
    }

    /**
     * @param  array{
     *     search: string,
     *     user_ids: list<int>,
     *     causer_id: int|null,
     *     event: string,
     *     log_name: string,
     *     date_from: string,
     *     date_to: string,
     *     subject_type: string,
     *     subject_id: string
     * }  $filters
     * @return Builder<Activity>
     */
    public function filteredQuery(string $organisationId, array $filters): Builder
    {
        $startedAt = now();

        return $this->unmaskedQuery($organisationId, $filters)
            ->afterQuery(fn (Collection $activities) => $this->erasures->mask($activities, $startedAt));
    }

    /**
     * @param  array{search: string, user_ids: list<int>, causer_id: int|null, event: string, log_name: string, date_from: string, date_to: string, subject_type: string, subject_id: string}  $filters
     * @return Builder<Activity>
     */
    private function unmaskedQuery(string $organisationId, array $filters): Builder
    {
        $query = Activity::query()->useWritePdo()
            ->forOrganisation($organisationId)
            ->with(['causer' => fn ($query) => $query->withTrashed(), 'subject'])
            ->latest('id');

        if ($filters['user_ids'] !== []) {
            $query->where('causer_type', (new User)->getMorphClass())
                ->whereIn('causer_id', $filters['user_ids']);
        }

        if ($filters['event'] !== '') {
            $query->forEvent($filters['event']);
        }

        if ($filters['log_name'] !== '') {
            $query->inLog($filters['log_name']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        if ($filters['subject_type'] !== '' && $filters['subject_id'] !== '') {
            $query->where('subject_type', $filters['subject_type'])
                ->where('subject_id', $filters['subject_id']);
        }

        return $query;
    }

    /**
     * @param  array{
     *     search: string,
     *     user_ids: list<int>,
     *     causer_id: int|null,
     *     event: string,
     *     log_name: string,
     *     date_from: string,
     *     date_to: string,
     *     subject_type: string,
     *     subject_id: string
     * }  $filters
     * @return LengthAwarePaginator<int, Activity>
     */
    public function paginate(string $organisationId, array $filters, int $perPage): LengthAwarePaginator
    {
        if ($filters['search'] === '') {
            return $this->filteredQuery($organisationId, $filters)->paginate($perPage);
        }

        $page = Paginator::resolveCurrentPage();
        $start = ($page - 1) * $perPage;
        $total = 0;
        $rows = [];
        foreach ($this->rows($organisationId, $filters) as $activity) {
            if ($total >= $start && count($rows) < $perPage) {
                $rows[] = $activity;
            }
            $total++;
        }

        return new LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => Paginator::resolveCurrentPath()]);
    }

    /**
     * Match text in SQL with the database's normal collation. Then omit description-only matches
     * for pending erasures before they can affect the count or be exported.
     *
     * @param  array{search: string, user_ids: list<int>, causer_id: int|null, event: string, log_name: string, date_from: string, date_to: string, subject_type: string, subject_id: string}  $filters
     * @return iterable<Activity>
     */
    public function rows(string $organisationId, array $filters, ?int $limit = null): iterable
    {
        if ($filters['search'] === '') {
            yield from $this->filteredQuery($organisationId, $filters)
                ->when($limit !== null, static fn (Builder $query) => $query->limit($limit))
                ->lazyByIdDesc(PendingErasureMaskService::ACTIVITY_BATCH_SIZE);

            return;
        }

        $term = '%'.$filters['search'].'%';
        $query = $this->unmaskedQuery($organisationId, $filters)->select('activity_log.*')
            ->selectRaw('case when subject_type like ? or event like ? then 1 else 0 end as matches_metadata', [$term, $term])
            ->where(fn (Builder $matches) => $matches->where('description', 'like', $term)
                ->orWhere('subject_type', 'like', $term)->orWhere('event', 'like', $term));
        $startedAt = now();
        $emitted = 0;
        foreach ($query->lazyByIdDesc(PendingErasureMaskService::ACTIVITY_BATCH_SIZE)->chunk(PendingErasureMaskService::ACTIVITY_BATCH_SIZE) as $page) {
            $activities = $page->collect();
            $this->erasures->mask($activities, $startedAt);
            foreach ($activities as $activity) {
                if ((bool) $activity->getAttribute('matches_metadata') || ($activity->getAttributes()['erasure_search_excluded'] ?? false) !== true) {
                    yield $activity;

                    if ($limit !== null && ++$emitted >= $limit) {
                        return;
                    }
                }
            }
        }
    }

    /**
     * Filter options: users who hold a principal in the organisation.
     *
     * @return list<array{id: int|string, name: string, email: string}>
     */
    public function causersForOrganisation(string $organisationId): array
    {
        /** @var list<array{id: int|string, name: string, email: string}> $rows */
        $rows = User::query()
            ->whereHas('principals', function ($query) use ($organisationId): void {
                $query->where('organisation_id', $organisationId);
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(100)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $causer): array => [
                'id' => $causer->id,
                'name' => $causer->name,
                'email' => $causer->email,
            ])
            ->values()
            ->all();

        return $rows;
    }

    /**
     * Causer ids from `user_ids[]`, a comma-separated `user_ids` string (FilterBar), or the
     * legacy single `causer_id` / `user_id` of a deep link.
     *
     * @return list<int>
     */
    private function userIdsFromRequest(Request $request): array
    {
        $raw = $request->input('user_ids', $request->input('causer_id', $request->input('user_id')));

        if (is_string($raw)) {
            $ids = explode(',', $raw);
        } elseif (is_array($raw)) {
            $ids = $raw;
        } else {
            $ids = [$raw];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }
}
