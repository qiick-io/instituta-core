<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\VisibilityEnum;
use App\Data\StatsPeriodData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\BrainResultKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\AgentSession;
use App\Models\Item;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Do lessons work? Repeat errors after approval, useful recalls and graduation, for a period and the one
 * before it. Shared by the lessons view of instituta_stats and the dashboard, so both agree. It returns
 * lesson IDs, a display title and counts: no person, credential or session identifier.
 *
 * @phpstan-type RepeatErrors array{count: int, counted: int, tasks: int|null, rate: float|null, insufficient_data: bool, is_available: bool}
 * @phpstan-type Recalls array{deliveries: int, helped: int, applied: int, not_helped: array{total: int, not_helped: int, repeated: int, new_mistake: int}, tasks_with_outcome: int, useful_tasks: int, useful_share: float|null, reported_share: float|null, insufficient_data: bool}
 * @phpstan-type Graduation array{ready_to_end: int, covered_by_rule: int, fixed_at_source: int, ended_within_days: int, eligible: int, ended_share: float|null, insufficient_data: bool, median_days: float|null}
 * @phpstan-type Window array{repeat_errors: RepeatErrors, recalls: Recalls, graduation: Graduation}
 * @phpstan-type OutcomeReport array{id: string, recorded_on: string, outcome: string, reason: string|null, task_stable_key: string|null, task_title: string|null}
 * @phpstan-type OutcomeReportsByKind array{helped: list<OutcomeReport>, applied: list<OutcomeReport>, not_helped: list<OutcomeReport>}
 * @phpstan-type LessonRow array{lesson_id: string, proposal_id: string, title: string, activity_type: string, outcome_kind: string, repeat_errors: RepeatErrors, recalls: Recalls, outcome_reports?: OutcomeReportsByKind}
 */
final readonly class AgentLessonMetricsService
{
    public const int PAGE_SIZE = 50;

    /** Recent outcome rows per outcome kind on each lesson row. */
    private const int RECENT_OUTCOME_REPORTS_PER_KIND = 10;

    /** The page size the readiness check accepts. */
    private const int READINESS_PAGE = 25;

    private const int LESSON_BATCH_SIZE = 25;

    private const int PER_TASKS = 100;

    /** Below this many lessons whose 30 days are over, only counts are shown. */
    public const int MIN_GRADUATION_SAMPLE = 5;

    private const array DELIVERED = [AgentLessonDeliveryStateEnum::Before->value, AgentLessonDeliveryStateEnum::After->value];

    public function __construct(
        private PerimeterScopeColumnsService $scopeColumns,
        private AgentLessonCaseService $cases,
        private AgentLessonReadinessService $readiness,
        private BrainUsageService $usage,
        private ProposalTextScanService $scan,
    ) {}

    /**
     * @return array{period: array{from: string, to: string, days: int}, previous_period: array{from: string, to: string, days: int}, measured_since: string|null, current: Window, previous: Window, lessons: list<LessonRow>, next_cursor: string|null}
     */
    public function metrics(PerimeterData $perimeter, ?User $reviewer, StatsPeriodData $period, ?string $productId, ?string $cursor = null, bool $includeOutcomes = false): array
    {
        // One snapshot: an hourly rollup between the reads of the totals and of rolled_up_at would let in a repeat without its task.
        return DB::transaction(function () use ($perimeter, $reviewer, $period, $productId, $cursor, $includeOutcomes): array {
            // PostgreSQL takes a new snapshot per statement by default. MySQL repeats its first read already.
            if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('set transaction isolation level repeatable read');
            }

            return $this->measure($perimeter, $reviewer, $period, $productId, $cursor, $includeOutcomes);
        });
    }

    /**
     * @return array{period: array{from: string, to: string, days: int}, previous_period: array{from: string, to: string, days: int}, measured_since: string|null, current: Window, previous: Window, lessons: list<LessonRow>, next_cursor: string|null}
     */
    private function measure(PerimeterData $perimeter, ?User $reviewer, StatsPeriodData $period, ?string $productId, ?string $cursor, bool $includeOutcomes): array
    {
        [$organisationId, , $scopeProductId] = $this->scopeColumns->columnsFor($perimeter);
        $productId ??= $scopeProductId;
        $binding = hash('sha256', serialize([$perimeter, $productId, $period->from, $period->to]));
        $after = $this->readCursor($binding, $cursor);
        $levels = array_column($this->usage->visibleLevels($perimeter), 'value');
        $windows = [[$period->from, $period->to], [$period->previousFrom, $period->previousTo]];
        $totals = [[], []];
        $graduation = [[], []];
        $days = [[], []];
        $tasks = [0, 0];
        $page = [];
        $measuredSince = null;
        $lastActivity = null;

        $lessons = AgentLesson::query()->where('organisation_id', $organisationId)->whereNotNull('item_id')->whereNotNull('approved_at')
            ->when($productId !== null, static fn (EloquentBuilder $query) => $query->where('product_id', $productId))
            ->select('id', 'proposal_id', 'item_id', 'product_id', 'activity_type', 'outcome_kind', 'approved_at', 'takeaway')
            ->orderBy('product_id')->orderBy('activity_type')->orderBy('id');
        $lessonCursor = '';
        do {
            $batch = $lessons->cursorPaginate(self::LESSON_BATCH_SIZE, cursorName: 'lesson_batch', cursor: $lessonCursor);
            $lessonCursor = $batch->nextCursor()?->encode();
            $visible = array_flip($this->cases->visibleItemIds($perimeter, array_values($batch->getCollection()->pluck('item_id')->all())));
            $candidates = $batch->getCollection()->filter(static fn (AgentLesson $lesson): bool => isset($visible[$lesson->item_id]))->values();
            if ($candidates->isEmpty()) {
                continue;
            }

            $ids = array_values($candidates->map(static fn (AgentLesson $lesson): string => $lesson->id)->all());
            $endings = DB::table('agent_lesson_endings')->whereIn('lesson_id', $ids)->get(['lesson_id', 'ending', 'ended_at'])->keyBy('lesson_id');
            $readyOn = $this->readyDates($perimeter, $reviewer, $candidates, $endings);
            foreach ($windows as $position => [$from, $to]) {
                $outcomes[$position] = $this->outcomeCounts($ids, $levels, $from, $to);
                $deliveries[$position] = DB::table('brain_item_days')->whereIn('item_id', $candidates->pluck('item_id')->all())
                    ->whereBetween('day', [$from, $to])->groupBy('item_id')
                    ->selectRaw('item_id, sum(lesson_deliveries) as total')->pluck('total', 'item_id');
                $this->graduation($candidates, $readyOn, $endings, $from, $to, $graduation[$position], $days[$position]);
            }

            foreach ($candidates as $lesson) {
                $approved = $lesson->approved_at?->toDateString();
                if ($approved !== null && ($measuredSince === null || $approved < $measuredSince)) {
                    $measuredSince = $approved;
                }

                $activity = [$lesson->product_id, $lesson->activity_type];
                if ($activity !== $lastActivity) {
                    $canCountProduct = $productId !== null || app(BrainPerimeterQueryService::class)
                        ->restrict(Product::query(), $perimeter, recordIds: [$lesson->product_id])->whereKey($lesson->product_id)->exists();
                    $calls = $canCountProduct ? $this->usage->visibleCalls($perimeter, $lesson->product_id)?->where('activity_type', $lesson->activity_type) : null;
                    foreach ($windows as $position => [$from, $to]) {
                        $tasks[$position] = $calls === null ? 0 : (int) (clone $calls)->whereBetween('day', [$from, $to])->sum('tasks');
                        $totals[$position]['tasks'] = ($totals[$position]['tasks'] ?? 0) + $tasks[$position];
                    }
                    $lastActivity = $activity;
                }

                foreach ($windows as $position => $_window) {
                    $counts = (array) ($outcomes[$position][$lesson->id] ?? []);
                    unset($counts['lesson_id']);
                    $counts['deliveries'] = (int) ($deliveries[$position][$lesson->item_id] ?? 0);
                    foreach ($counts as $kind => $count) {
                        $totals[$position][$kind] = ($totals[$position][$kind] ?? 0) + (int) $count;
                    }

                    if ($position !== 0 || ($after !== null && [-$counts['deliveries'], $lesson->id] <= $after)) {
                        continue;
                    }

                    $page[] = [
                        'lesson_id' => $lesson->id,
                        'proposal_id' => $lesson->proposal_id,
                        'title' => $this->lessonTitle($lesson->takeaway),
                        'activity_type' => $lesson->activity_type,
                        'outcome_kind' => $lesson->outcome_kind,
                        'repeat_errors' => self::repeatErrors((int) ($counts['repeats'] ?? 0), (int) ($counts['counted'] ?? 0), $levels === [] ? null : $tasks[$position]),
                        'recalls' => self::recalls($counts),
                    ];
                }
            }

            usort($page, static fn (array $first, array $second): int => [-$first['recalls']['deliveries'], $first['lesson_id']] <=> [-$second['recalls']['deliveries'], $second['lesson_id']]);
            $page = array_slice($page, 0, self::PAGE_SIZE + 1);
        } while ($lessonCursor !== null);

        $hasMore = count($page) > self::PAGE_SIZE;
        $page = array_slice($page, 0, self::PAGE_SIZE);
        $last = end($page);
        $next = $hasMore && $last !== false
            ? Crypt::encryptString(json_encode([$binding, -$last['recalls']['deliveries'], $last['lesson_id']], JSON_THROW_ON_ERROR))
            : null;
        if ($includeOutcomes) {
            foreach ($page as &$row) {
                $recent = $this->recentOutcomes($row['lesson_id'], $period);
                $row['outcome_reports'] = $this->outcomeReportsByKind(
                    $recent, $period->from, $period->to, $this->taskLabels($perimeter, $recent, $period->from, $period->to), $row['lesson_id'],
                );
            }
        }

        return [
            'period' => ['from' => $period->from, 'to' => $period->to, 'days' => $period->length],
            'previous_period' => ['from' => $period->previousFrom, 'to' => $period->previousTo, 'days' => $period->length],
            'measured_since' => $measuredSince,
            'current' => $this->window($totals[0], $graduation[0], $days[0], $levels !== []),
            'previous' => $this->window($totals[1], $graduation[1], $days[1], $levels !== []),
            'lessons' => $page,
            'next_cursor' => $next,
        ];
    }

    /** @return array{int, string}|null */
    private function readCursor(string $binding, ?string $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }

        try {
            $position = json_decode(Crypt::decryptString($cursor), true);
            if (is_array($position) && ($position[0] ?? null) === $binding && is_int($position[1] ?? null) && is_string($position[2] ?? null)) {
                return [$position[1], $position[2]];
            }
        } catch (DecryptException) {
            // Invalid and stale cursors use the same restart message.
        }

        throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The lesson stats cursor is invalid. Start the list again.');
    }

    /**
     * @param  array<string, int>  $totals
     * @param  array<string, int>  $graduation
     * @param  array<int, int>  $days  Number of endings at each elapsed day.
     * @return Window
     */
    private function window(array $totals, array $graduation, array $days, bool $hasTasks): array
    {
        $graduation += ['ready_to_end' => 0, 'covered_by_rule' => 0, 'fixed_at_source' => 0, 'ended_within_days' => 0, 'eligible' => 0];
        $sample = array_sum($days);
        $median = $sample === 0 ? null : 0.0;
        if ($median !== null) {
            $middle = [intdiv($sample - 1, 2), intdiv($sample, 2)];
            ksort($days, SORT_NUMERIC);
            $seen = 0;
            foreach ($days as $day => $count) {
                foreach ($middle as $index => $position) {
                    if ($position < $seen + $count) {
                        $median += $day / 2;
                        unset($middle[$index]);
                    }
                }
                $seen += $count;
            }
        }

        return [
            'repeat_errors' => self::repeatErrors($totals['repeats'] ?? 0, $totals['counted'] ?? 0, $hasTasks ? ($totals['tasks'] ?? 0) : null),
            'recalls' => self::recalls($totals),
            'graduation' => [
                'ready_to_end' => $graduation['ready_to_end'],
                'covered_by_rule' => $graduation['covered_by_rule'],
                'fixed_at_source' => $graduation['fixed_at_source'],
                'ended_within_days' => $graduation['ended_within_days'],
                'eligible' => $graduation['eligible'],
                'ended_share' => $graduation['eligible'] < self::MIN_GRADUATION_SAMPLE ? null : round($graduation['ended_within_days'] / $graduation['eligible'] * 100, 1),
                'insufficient_data' => $graduation['eligible'] < self::MIN_GRADUATION_SAMPLE,
                'median_days' => $median,
            ],
        ];
    }

    /** @param list<string> $ids */
    private function outcomes(array $ids, string $from, string $to, bool $includeDetails = false): Builder
    {
        $columns = ['lesson_id', 'outcome', 'delivery', 'recorded_on', 'counted_on', 'agent_session_id'];
        if ($includeDetails) {
            $columns[] = 'reason';
        }

        $records = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->whereBetween('recorded_on', [$from, $to])
            ->select([...$columns, 'task_item_id'])
            ->selectRaw('null as session_key');
        $sessions = DB::table('agent_lesson_session_outcomes')->whereIn('lesson_id', $ids)->whereBetween('recorded_on', [$from, $to])
            ->select($columns)->selectRaw('null as task_item_id')->addSelect('session_key');

        return DB::query()->fromSub($records->unionAll($sessions), 'reports');
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>  $levels
     * @return Collection<string, \stdClass>
     */
    private function outcomeCounts(array $ids, array $levels, string $from, string $to): Collection
    {
        $driver = DB::connection()->getDriverName();
        $task = $driver === 'pgsql' ? 'coalesce(cast(task_item_id as text), session_key)' : 'coalesce(task_item_id, session_key)';
        $isUnfiltered = in_array(VisibilityEnum::Restricted->value, $levels, true);
        $counted = DB::table('contract_calls')->whereColumn('contract_calls.agent_session_id', 'reports.agent_session_id')
            ->where('is_task_start', true)->whereNotNull('rolled_up_at')
            ->when(! $isUnfiltered, static fn (Builder $calls) => $calls->where(static fn (Builder $seen) => $seen->whereIn('top_visibility', $levels)
                ->orWhere(static fn (Builder $empty) => $empty->whereNull('top_visibility')->whereNotNull('client_type')
                    ->where(static fn (Builder $kind) => $kind->whereNull('result_kind')->orWhereNotIn('result_kind', [BrainResultKindEnum::Governing->value, BrainResultKindEnum::Evidence->value])))));
        $waiting = DB::table('contract_calls')->where('is_task_start', true)->whereNull('rolled_up_at')
            ->whereColumn('target_product_id', 'agent_lessons.product_id')->whereRaw('date(called_at) = reports.counted_on');
        $countedTask = DB::query()->selectRaw('1')->whereBetween('reports.counted_on', [$from, $to])
            ->where(function (Builder $known) use ($levels, $counted, $isUnfiltered, $waiting): void {
                if ($levels === []) {
                    $known->whereRaw('1 = 0');

                    return;
                }

                $known->whereExists($counted);
                if ($isUnfiltered) {
                    $known->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('reports.agent_session_id')
                        ->where('reports.counted_on', '<', AgentSession::retentionCutoff()->toDateString())->whereNotExists($waiting));
                }
            });
        $eligible = $this->outcomes($ids, $from, $to)->join('agent_lessons', 'agent_lessons.id', '=', 'reports.lesson_id')
            ->select('reports.lesson_id', 'reports.outcome', 'reports.delivery')
            ->selectRaw("$task as task_key")
            ->selectRaw('case when reports.outcome = ? and recorded_on >= date(agent_lessons.approved_at) then 1 else 0 end as is_repeat', [AgentLessonOutcomeEnum::Repeated->value])
            ->selectSub($countedTask, 'is_counted');

        $counts = DB::query()->fromSub($eligible, 'eligible_reports')->groupBy('lesson_id')->select('lesson_id')
            ->selectRaw('count(distinct case when is_repeat = 1 then task_key end) as repeats')
            ->selectRaw('count(distinct case when is_repeat = 1 and is_counted = 1 then task_key end) as counted')
            ->selectRaw('count(distinct case when delivery in (?, ?) then task_key end) as tasks_with_outcome', self::DELIVERED)
            ->selectRaw('count(distinct case when delivery in (?, ?) and outcome in (?, ?) then task_key end) as useful_tasks', [
                ...self::DELIVERED, AgentLessonOutcomeEnum::Helped->value, AgentLessonOutcomeEnum::Applied->value,
            ]);
        foreach ([
            'helped' => AgentLessonOutcomeEnum::Helped, 'applied' => AgentLessonOutcomeEnum::Applied, 'not_helped' => AgentLessonOutcomeEnum::NotHelped,
            'repeated' => AgentLessonOutcomeEnum::Repeated, 'new_mistake' => AgentLessonOutcomeEnum::NewMistake,
        ] as $alias => $outcome) {
            $counts->selectRaw("sum(case when delivery in (?, ?) and outcome = ? then 1 else 0 end) as {$alias}", [...self::DELIVERED, $outcome->value]);
        }

        return $counts->get()->keyBy('lesson_id');
    }

    /** @return Collection<int, \stdClass> */
    private function recentOutcomes(string $lessonId, StatsPeriodData $period): Collection
    {
        $reports = $this->outcomes([$lessonId], $period->from, $period->to, includeDetails: true)
            ->whereIn('delivery', self::DELIVERED)->orderByDesc('recorded_on')->orderBy('task_item_id')->orderBy('session_key')
            ->limit(self::RECENT_OUTCOME_REPORTS_PER_KIND);

        return (clone $reports)->where('outcome', AgentLessonOutcomeEnum::Helped->value)->get()
            ->concat((clone $reports)->where('outcome', AgentLessonOutcomeEnum::Applied->value)->get())
            ->concat($reports->whereIn('outcome', [
                AgentLessonOutcomeEnum::NotHelped->value, AgentLessonOutcomeEnum::Repeated->value, AgentLessonOutcomeEnum::NewMistake->value,
            ])->get())->values();
    }

    /**
     * The day each lesson became ready to end, for the lessons that are: open ones that the readiness check
     * finds ready for this reader now (readable cases and better result, the reviewer conditions), and ended
     * ones that had the cases and a better result. The day is the third case or the first better result, whichever is later.
     * shortcut: the day is derived, as readiness is computed and not stored. Store a dated transition if it must be exact.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  Collection<string, \stdClass>  $endings
     * @return array<string, string>
     */
    private function readyDates(PerimeterData $perimeter, ?User $reviewer, Collection $lessons, Collection $endings): array
    {
        $open = array_values($lessons->reject(static fn (AgentLesson $lesson): bool => $endings->has($lesson->id))->pluck('id')->all());
        $ready = $endings->keys()->flip()->all();
        if ($reviewer !== null) {
            foreach (array_chunk($open, self::READINESS_PAGE) as $page) {
                foreach ($this->readiness->ready($perimeter, $reviewer, $page) as $entry) {
                    $ready[$entry['lesson']->id] = true;
                }
            }
        }
        $ids = array_keys($ready);
        $helped = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->where('outcome', AgentLessonOutcomeEnum::Helped->value)
            ->groupBy('lesson_id')->selectRaw('lesson_id, min(recorded_on) as first_on')->pluck('first_on', 'lesson_id');
        $dates = [];
        foreach ($lessons->filter(static fn (AgentLesson $lesson): bool => isset($ready[$lesson->id])) as $lesson) {
            $third = $this->cases->thirdCaseOn($lesson);
            // An ending alone is no proof: a fix at the source can close a lesson that never had enough cases.
            if ($third !== null && isset($helped[$lesson->id])) {
                $dates[$lesson->id] = max($third, (string) $helped[$lesson->id]);
            }
        }

        return $dates;
    }

    /**
     * Keep a histogram so the median uses every ending without storing one row per lesson.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array<string, string>  $readyOn
     * @param  Collection<string, \stdClass>  $endings
     * @param  array<string, int>  $result
     * @param  array<int, int>  $days
     */
    private function graduation(Collection $lessons, array $readyOn, Collection $endings, string $from, string $to, array &$result, array &$days): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $result += ['ready_to_end' => 0, 'covered_by_rule' => 0, 'fixed_at_source' => 0, 'ended_within_days' => 0, 'eligible' => 0];
        foreach ($lessons as $lesson) {
            $ready = $readyOn[$lesson->id] ?? null;
            if ($ready === null || $ready < $from || $ready > $to) {
                continue;
            }
            $result['ready_to_end']++;
            $ending = $endings->get($lesson->id);
            $readyDay = CarbonImmutable::parse($ready, 'UTC');
            $deadline = $readyDay->addDays(AgentLessonEffectService::ENDING_DAYS);
            $endedOn = $ending === null ? null : CarbonImmutable::parse($ending->ended_at, 'UTC')->startOfDay();
            if ($endedOn !== null) {
                $result[$ending->ending === AgentLessonEndingEnum::PromotedToRule->value ? 'covered_by_rule' : 'fixed_at_source']++;
                $elapsed = max(0, (int) $readyDay->diffInDays($endedOn));
                $days[$elapsed] = ($days[$elapsed] ?? 0) + 1;
            }
            $isEndedInTime = $endedOn !== null && $endedOn <= $deadline;
            $result['ended_within_days'] += (int) $isEndedInTime;
            $result['eligible'] += (int) ($isEndedInTime || $today > $deadline);
        }
    }

    /**
     * @param  int|null  $tasks  Null when the reader's limits hide the task totals.
     * @return RepeatErrors
     */
    private static function repeatErrors(int $count, int $counted, ?int $tasks): array
    {
        $isMeasured = $tasks !== null && $tasks >= AgentLessonEffectService::MIN_TASKS;

        return [
            'count' => $count, 'counted' => $counted, 'tasks' => $tasks,
            'rate' => $isMeasured ? round($counted / $tasks * self::PER_TASKS, 2) : null,
            'insufficient_data' => $tasks !== null && ! $isMeasured, 'is_available' => $tasks !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $counts  Database rollups for the reports of one lesson or window.
     * @return Recalls
     */
    private static function recalls(array $counts): array
    {
        $deliveries = (int) ($counts['deliveries'] ?? 0);
        $withOutcome = (int) ($counts['tasks_with_outcome'] ?? 0);
        $useful = (int) ($counts['useful_tasks'] ?? 0);
        $notHelped = ['not_helped' => (int) ($counts['not_helped'] ?? 0), 'repeated' => (int) ($counts['repeated'] ?? 0), 'new_mistake' => (int) ($counts['new_mistake'] ?? 0)];
        $isMeasured = $withOutcome >= AgentLessonEffectService::MIN_TASKS;

        return [
            'deliveries' => $deliveries,
            'helped' => (int) ($counts['helped'] ?? 0),
            'applied' => (int) ($counts['applied'] ?? 0),
            'not_helped' => ['total' => array_sum($notHelped), ...$notHelped],
            'tasks_with_outcome' => $withOutcome,
            'useful_tasks' => $useful,
            'useful_share' => $isMeasured ? round($useful / $withOutcome * 100, 1) : null,
            'reported_share' => $deliveries >= AgentLessonEffectService::MIN_TASKS ? round(min($withOutcome, $deliveries) / $deliveries * 100, 1) : null,
            'insufficient_data' => ! $isMeasured,
        ];
    }

    /** The first line agents see, with hidden characters revealed for display. */
    private function lessonTitle(string $takeaway): string
    {
        $visible = $this->scan->visible($takeaway);
        $line = trim(strtok($visible, "\r\n") ?: $visible);

        return $line !== '' ? $line : $visible;
    }

    /**
     * @param  Collection<int, \stdClass>  $outcomes
     * @param  array<string, array{stable_key: string, title: string|null}>  $taskLabels
     * @return OutcomeReportsByKind
     */
    private function outcomeReportsByKind(Collection $outcomes, string $from, string $to, array $taskLabels, string $lessonId): array
    {
        $isInside = static fn (mixed $day): bool => (string) $day >= $from && (string) $day <= $to;
        $delivered = $outcomes
            ->filter(static fn (\stdClass $row): bool => $isInside($row->recorded_on) && in_array($row->delivery, self::DELIVERED, true))
            ->sortByDesc(static fn (\stdClass $row): string => (string) $row->recorded_on);
        /** @return OutcomeReport */
        $map = function (\stdClass $row) use ($taskLabels, $lessonId): array {
            $taskId = $row->task_item_id ?? null;
            $task = $taskId !== null ? ($taskLabels[(string) $taskId] ?? null) : null;
            $reason = $row->reason ?? null;
            $visibleReason = is_string($reason) && $reason !== '' ? trim($this->scan->visible($reason)) : null;

            return [
                'id' => self::outcomeReportId($lessonId, $row),
                'recorded_on' => (string) $row->recorded_on,
                'outcome' => (string) $row->outcome,
                'reason' => $visibleReason !== '' ? $visibleReason : null,
                'task_stable_key' => $task['stable_key'] ?? null,
                'task_title' => $task['title'] ?? null,
            ];
        };
        /**
         * @return list<OutcomeReport>
         */
        $take = function (string ...$kinds) use ($delivered, $map): array {
            $reports = $delivered
                ->filter(static fn (\stdClass $row): bool => in_array((string) $row->outcome, $kinds, true))
                ->take(self::RECENT_OUTCOME_REPORTS_PER_KIND)
                ->map($map)
                ->values()
                ->all();

            return array_values($reports);
        };

        /** @var OutcomeReportsByKind $byKind */
        $byKind = [
            'helped' => $take(AgentLessonOutcomeEnum::Helped->value),
            'applied' => $take(AgentLessonOutcomeEnum::Applied->value),
            'not_helped' => $take(
                AgentLessonOutcomeEnum::NotHelped->value,
                AgentLessonOutcomeEnum::Repeated->value,
                AgentLessonOutcomeEnum::NewMistake->value,
            ),
        ];

        return $byKind;
    }

    private static function outcomeReportId(string $lessonId, \stdClass $row): string
    {
        return hash('sha256', implode('|', [
            $lessonId,
            (string) $row->outcome,
            (string) $row->recorded_on,
            (string) ($row->task_item_id ?? ''),
            (string) ($row->session_key ?? ''),
        ]));
    }

    /**
     * @param  Collection<int, \stdClass>  $outcomes
     * @return array<string, array{stable_key: string, title: string|null}>
     */
    private function taskLabels(PerimeterData $perimeter, Collection $outcomes, string $from, string $to): array
    {
        $isInside = static fn (mixed $day): bool => (string) $day >= $from && (string) $day <= $to;
        /** @var list<string> $itemIds */
        $itemIds = array_values($outcomes
            ->filter(static fn (\stdClass $row): bool => $isInside($row->recorded_on) && in_array($row->delivery, self::DELIVERED, true))
            ->pluck('task_item_id')->filter()->map(static fn (mixed $id): string => (string) $id)->unique()->values()->all());
        if ($itemIds === []) {
            return [];
        }
        $visible = array_flip($this->cases->visibleItemIds($perimeter, $itemIds));
        if ($visible === []) {
            return [];
        }

        return Item::query()->whereIn('id', array_keys($visible))
            ->get(['id', 'stable_key', 'title'])
            ->mapWithKeys(static fn (Item $item): array => [
                $item->id => ['stable_key' => (string) $item->stable_key, 'title' => $item->title],
            ])->all();
    }
}
