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
use App\Models\AgentLesson;
use App\Models\AgentSession;
use App\Models\Item;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
    public function metrics(PerimeterData $perimeter, ?User $reviewer, StatsPeriodData $period, ?string $productId, int $offset = 0, bool $includeOutcomes = false): array
    {
        // One snapshot: an hourly rollup between the reads of the totals and of rolled_up_at would let in a repeat without its task.
        return DB::transaction(function () use ($perimeter, $reviewer, $period, $productId, $offset, $includeOutcomes): array {
            // PostgreSQL takes a new snapshot per statement by default. MySQL repeats its first read already.
            if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('set transaction isolation level repeatable read');
            }

            return $this->measure($perimeter, $reviewer, $period, $productId, $offset, $includeOutcomes);
        });
    }

    /**
     * @return array{period: array{from: string, to: string, days: int}, previous_period: array{from: string, to: string, days: int}, measured_since: string|null, current: Window, previous: Window, lessons: list<LessonRow>, next_cursor: string|null}
     */
    private function measure(PerimeterData $perimeter, ?User $reviewer, StatsPeriodData $period, ?string $productId, int $offset, bool $includeOutcomes): array
    {
        $lessons = $this->lessons($perimeter, $productId);
        $ids = $lessons->pluck('id')->all();
        $columns = ['lesson_id', 'outcome', 'delivery', 'recorded_on', 'counted_on', 'agent_session_id', 'reason'];
        $range = [$period->previousFrom, $period->to];
        $outcomes = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->whereBetween('recorded_on', $range)->get([...$columns, 'task_item_id'])
            ->each(static function (\stdClass $row): void {
                $row->task = (string) $row->task_item_id;
                $row->session_key = null;
            })
            ->concat(DB::table('agent_lesson_session_outcomes')->whereIn('lesson_id', $ids)->whereBetween('recorded_on', $range)->get([...$columns, 'session_key'])
                ->each(static function (\stdClass $row): void {
                    $row->task_item_id = null;
                    $row->task = 'session:'.$row->session_key;
                }))
            ->groupBy('lesson_id');
        $deliveries = DB::table('brain_item_days')->whereIn('item_id', $lessons->pluck('item_id')->all())->whereBetween('day', [$period->previousFrom, $period->to])
            ->groupBy('item_id', 'day')->selectRaw('item_id, day, sum(lesson_deliveries) as total')->get()->groupBy('item_id');
        // Lessons of the same product and activity share a task denominator for each window.
        $tasks = $this->usage->visibleCalls($perimeter, $productId)?->whereIn('product_id', $lessons->pluck('product_id')->unique()->values()->all())
            ->whereIn('activity_type', $lessons->pluck('activity_type')->unique()->values()->all())->whereBetween('day', $range)
            ->groupBy('product_id', 'activity_type')->selectRaw(
                'product_id, activity_type, sum(case when day >= ? then tasks else 0 end) as current_tasks, sum(case when day < ? then tasks else 0 end) as previous_tasks',
                [$period->from, $period->from],
            )->get()->keyBy(static fn (\stdClass $row): string => $row->product_id.'|'.$row->activity_type);
        $endings = DB::table('agent_lesson_endings')->whereIn('lesson_id', $ids)->get(['lesson_id', 'ending', 'ended_at'])->keyBy('lesson_id');
        $readyOn = $this->readyDates($perimeter, $reviewer, $lessons, $endings);

        $data = [
            'outcomes' => $outcomes, 'deliveries' => $deliveries, 'endings' => $endings, 'ready_on' => $readyOn,
            'countable' => $this->countableSessions($perimeter, $outcomes->flatten(1), $lessons),
        ];
        [$current, $rows] = $this->window($lessons, $data, $tasks?->map(static fn (\stdClass $row): int => (int) $row->current_tasks)->all(), $period->from, $period->to);
        [$previous] = $this->window($lessons, $data, $tasks?->map(static fn (\stdClass $row): int => (int) $row->previous_tasks)->all(), $period->previousFrom, $period->previousTo);
        usort($rows, static fn (array $first, array $second): int => [$second['recalls']['deliveries'], $first['lesson_id']] <=> [$first['recalls']['deliveries'], $second['lesson_id']]);
        $pageRows = array_slice($rows, $offset, self::PAGE_SIZE);
        if ($includeOutcomes && $pageRows !== []) {
            $pageLessonIds = array_column($pageRows, 'lesson_id');
            $pageOutcomes = $outcomes->only($pageLessonIds)->flatten(1);
            $taskLabels = $this->taskLabels($perimeter, $pageOutcomes, $period->from, $period->to);
            $pageRows = array_map(fn (array $row): array => [
                ...$row,
                'outcome_reports' => $this->outcomeReportsByKind(
                    $outcomes->get($row['lesson_id']) ?? new Collection,
                    $period->from,
                    $period->to,
                    $taskLabels,
                    $row['lesson_id'],
                ),
            ], $pageRows);
        }

        return [
            'period' => ['from' => $period->from, 'to' => $period->to, 'days' => $period->length],
            'previous_period' => ['from' => $period->previousFrom, 'to' => $period->previousTo, 'days' => $period->length],
            'measured_since' => $lessons->min(static fn (AgentLesson $lesson): ?string => $lesson->approved_at?->toDateString()),
            'current' => $current,
            'previous' => $previous,
            'lessons' => $pageRows,
            'next_cursor' => count($rows) > $offset + self::PAGE_SIZE ? (string) ($offset + self::PAGE_SIZE) : null,
        ];
    }

    /**
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array{outcomes: Collection<array-key, Collection<int, \stdClass>>, deliveries: Collection<array-key, Collection<int, \stdClass>>, endings: Collection<array-key, \stdClass>, ready_on: array<string, string>, countable: \Closure(\stdClass): bool}  $data
     * @param  array<string, int>|null  $tasksByActivity  Null when the usage view cannot show task totals for this perimeter.
     * @return array{0: Window, 1: list<LessonRow>}
     */
    private function window(Collection $lessons, array $data, ?array $tasksByActivity, string $from, string $to): array
    {
        $isInside = static fn (mixed $day): bool => (string) $day >= $from && (string) $day <= $to;
        $rows = [];
        $repeats = 0;
        $counted = 0;
        $deliveries = 0;
        $reports = new Collection;
        $countedTasks = [];
        foreach ($lessons as $lesson) {
            $outcomes = $data['outcomes']->get($lesson->id) ?? new Collection;
            [$lessonRepeats, $lessonCounted] = $this->repeats($lesson, $outcomes, $isInside, $data['countable']);
            $lessonReports = $outcomes->filter(static fn (\stdClass $row): bool => $isInside($row->recorded_on) && in_array($row->delivery, self::DELIVERED, true))->values();
            $lessonDeliveries = (int) ($data['deliveries']->get($lesson->item_id) ?? new Collection)->filter(static fn (\stdClass $row): bool => $isInside($row->day))->sum('total');
            $activityKey = $lesson->product_id.'|'.$lesson->activity_type;
            $taskCount = $tasksByActivity === null ? null : ($tasksByActivity[$activityKey] ?? 0);
            $countedTasks[$activityKey] = $taskCount ?? 0;
            $rows[] = [
                'lesson_id' => $lesson->id,
                'proposal_id' => $lesson->proposal_id,
                'title' => $this->lessonTitle($lesson->takeaway),
                'activity_type' => $lesson->activity_type,
                'outcome_kind' => $lesson->outcome_kind,
                'repeat_errors' => self::repeatErrors($lessonRepeats, $lessonCounted, $taskCount),
                'recalls' => self::recalls($lessonDeliveries, $lessonReports),
            ];
            $repeats += $lessonRepeats;
            $counted += $lessonCounted;
            $deliveries += $lessonDeliveries;
            $reports = $reports->concat($lessonReports);
        }
        // Summed counts over the summed tasks of each product and activity once, never an average of rates.
        $tasks = $tasksByActivity === null ? null : array_sum($countedTasks);

        return [[
            'repeat_errors' => self::repeatErrors($repeats, $counted, $tasks),
            'recalls' => self::recalls($deliveries, $reports),
            'graduation' => $this->graduation($lessons, $data['ready_on'], $data['endings'], $isInside),
        ], $rows];
    }

    /**
     * The approved lessons the reader may open, with their text and evidence: the checks of the items view.
     *
     * @return Collection<int, AgentLesson>
     */
    private function lessons(PerimeterData $perimeter, ?string $productId): Collection
    {
        [$organisationId, , $scopeProductId] = $this->scopeColumns->columnsFor($perimeter);
        $lessons = AgentLesson::query()->where('organisation_id', $organisationId)->whereNotNull('item_id')->whereNotNull('approved_at')
            ->when($productId ?? $scopeProductId, static fn ($query, string $id) => $query->where('product_id', $id))
            ->orderBy('id')->get(['id', 'proposal_id', 'item_id', 'product_id', 'activity_type', 'outcome_kind', 'approved_at', 'takeaway']);
        $itemIds = array_values($lessons->pluck('item_id')->map(static fn (mixed $id): string => (string) $id)->all());
        $visible = array_flip($this->cases->visibleItemIds($perimeter, $itemIds));

        return $lessons->filter(static fn (AgentLesson $lesson): bool => isset($visible[$lesson->item_id]))->values();
    }

    /**
     * Distinct tasks, after the approval date, that repeated the mistake: a case merged into the lesson
     * or a repeated report. One task counts once even when both happen. The second number holds only the
     * repeats whose own task is in the daily totals, so a rate never has a repeat without its task.
     *
     * @param  Collection<int, \stdClass>  $outcomes
     * @return array{int, int}
     */
    private function repeats(AgentLesson $lesson, Collection $outcomes, \Closure $isInside, \Closure $isCountable): array
    {
        $approvedOn = (string) $lesson->approved_at?->toDateString();
        $repeats = $outcomes->filter(static fn (\stdClass $row): bool => $row->outcome === AgentLessonOutcomeEnum::Repeated->value
            && $isInside($row->recorded_on) && (string) $row->recorded_on >= $approvedOn);

        return [
            $repeats->map(static fn (\stdClass $row): string => self::taskKey($row))->unique()->count(),
            $repeats->filter(static fn (\stdClass $row): bool => $row->counted_on !== null && $isInside($row->counted_on) && $isCountable($row))
                ->map(static fn (\stdClass $row): string => self::taskKey($row))->unique()->count(),
        ];
    }

    /**
     * Whether a repeat's own task is in the totals this reader's denominator holds: rolled up, and at a
     * visibility level the usage view lets the reader count. A repeat whose session was pruned keeps no link
     * to its call: it counts only for a reader whose totals have no level filter, after the retention cutoff,
     * and once every task start of its product on that day is rolled up.
     *
     * @param  Collection<int, \stdClass>  $outcomes
     * @param  Collection<int, AgentLesson>  $lessons
     * @return \Closure(\stdClass): bool
     */
    private function countableSessions(PerimeterData $perimeter, Collection $outcomes, Collection $lessons): \Closure
    {
        $levels = array_column($this->usage->visibleLevels($perimeter), 'value');
        $isUnfiltered = in_array(VisibilityEnum::Restricted->value, $levels, true);
        $sessions = $outcomes->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->whereNotNull('counted_on')->pluck('agent_session_id')->filter()->unique()->values()->all();
        $countable = $sessions === [] || $levels === [] ? [] : DB::table('contract_calls')->whereIn('agent_session_id', $sessions)
            ->where('is_task_start', true)->whereNotNull('rolled_up_at')
            ->when(! $isUnfiltered, static fn ($calls) => $calls->where(static fn ($seen) => $seen->whereIn('top_visibility', $levels)
                // The same rule as the daily totals: without a level, only a measured call that returned nothing counts.
                ->orWhere(static fn ($empty) => $empty->whereNull('top_visibility')->whereNotNull('client_type')
                    ->where(static fn ($kind) => $kind->whereNull('result_kind')->orWhereNotIn('result_kind', [BrainResultKindEnum::Governing->value, BrainResultKindEnum::Evidence->value])))))
            ->pluck('agent_session_id')->flip()->all();

        // A session pruned before the retention cutoff left its rollup long done. One gone sooner was invalidated,
        // and nothing proves its task reached the totals, so its repeat stays out.
        $retainedFrom = AgentSession::retentionCutoff()->toDateString();
        $products = $lessons->pluck('product_id', 'id')->all();
        // Without the session, its rollup is proven only when no task start of that product and day still waits.
        $hasUnlinked = $outcomes->where('outcome', AgentLessonOutcomeEnum::Repeated->value)->whereNull('agent_session_id')
            ->contains(static fn (\stdClass $row): bool => $row->counted_on !== null && (string) $row->counted_on < $retainedFrom);
        $pendingDays = ! $isUnfiltered || ! $hasUnlinked ? [] : DB::table('contract_calls')->where('is_task_start', true)->whereNull('rolled_up_at')
            ->whereIn('target_product_id', array_values(array_unique($products)))
            ->selectRaw('distinct target_product_id, date(called_at) as day')->get()
            ->mapWithKeys(static fn (\stdClass $call): array => [$call->target_product_id.'|'.$call->day => true])->all();

        return static fn (\stdClass $row): bool => $row->agent_session_id === null
            ? $isUnfiltered && (string) $row->counted_on < $retainedFrom && ! isset($pendingDays[($products[$row->lesson_id] ?? '').'|'.$row->counted_on])
            : isset($countable[$row->agent_session_id]);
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
        $cases = $this->cases->rowsOf($ids);
        $helped = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->where('outcome', AgentLessonOutcomeEnum::Helped->value)
            ->groupBy('lesson_id')->selectRaw('lesson_id, min(recorded_on) as first_on')->pluck('first_on', 'lesson_id');
        $dates = [];
        foreach ($lessons->filter(static fn (AgentLesson $lesson): bool => isset($ready[$lesson->id])) as $lesson) {
            $third = ($cases->get($lesson->id) ?? new Collection)
                ->map(static fn (\stdClass $case): string => (string) ($case->recorded_on ?? $lesson->approved_at?->toDateString()))
                ->sort()->values()->get(AgentLessonEndingService::MIN_CASES - 1);
            // An ending alone is no proof: a fix at the source can close a lesson that never had enough cases.
            if ($third !== null && isset($helped[$lesson->id])) {
                $dates[$lesson->id] = max($third, (string) $helped[$lesson->id]);
            }
        }

        return $dates;
    }

    /**
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array<string, string>  $readyOn
     * @param  Collection<string, \stdClass>  $endings
     * @return Graduation
     */
    private function graduation(Collection $lessons, array $readyOn, Collection $endings, \Closure $isInside): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $result = ['ready_to_end' => 0, 'covered_by_rule' => 0, 'fixed_at_source' => 0, 'ended_within_days' => 0, 'eligible' => 0];
        $days = [];
        foreach ($lessons as $lesson) {
            $ready = $readyOn[$lesson->id] ?? null;
            if ($ready === null || ! $isInside($ready)) {
                continue;
            }
            $result['ready_to_end']++;
            $ending = $endings->get($lesson->id);
            $readyDay = CarbonImmutable::parse($ready, 'UTC');
            $deadline = $readyDay->addDays(AgentLessonEffectService::ENDING_DAYS);
            $endedOn = $ending === null ? null : CarbonImmutable::parse($ending->ended_at, 'UTC')->startOfDay();
            if ($endedOn !== null) {
                $result[$ending->ending === AgentLessonEndingEnum::PromotedToRule->value ? 'covered_by_rule' : 'fixed_at_source']++;
                $days[] = max(0, (int) $readyDay->diffInDays($endedOn));
            }
            $isEndedInTime = $endedOn !== null && $endedOn <= $deadline;
            $result['ended_within_days'] += (int) $isEndedInTime;
            // A lesson still inside its 30 days and open is neither a success nor a failure yet.
            $result['eligible'] += (int) ($isEndedInTime || $today > $deadline);
        }
        $median = collect($days)->median();

        return [
            ...$result,
            'ended_share' => $result['eligible'] < self::MIN_GRADUATION_SAMPLE ? null : round($result['ended_within_days'] / $result['eligible'] * 100, 1),
            'insufficient_data' => $result['eligible'] < self::MIN_GRADUATION_SAMPLE,
            'median_days' => $median === null ? null : round((float) $median, 1),
        ];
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
     * Outcomes reported in tasks that received the lesson. Each value stays separate.
     *
     * @param  Collection<int, \stdClass>  $reports
     * @return Recalls
     */
    private static function recalls(int $deliveries, Collection $reports): array
    {
        $count = static fn (AgentLessonOutcomeEnum $outcome): int => $reports->where('outcome', $outcome->value)->count();
        $tasks = static fn (Collection $rows): int => $rows->map(static fn (\stdClass $row): string => $row->lesson_id.'|'.self::taskKey($row))->unique()->count();
        $withOutcome = $tasks($reports);
        $useful = $tasks($reports->whereIn('outcome', [AgentLessonOutcomeEnum::Helped->value, AgentLessonOutcomeEnum::Applied->value]));
        $notHelped = ['not_helped' => $count(AgentLessonOutcomeEnum::NotHelped), 'repeated' => $count(AgentLessonOutcomeEnum::Repeated), 'new_mistake' => $count(AgentLessonOutcomeEnum::NewMistake)];
        $isMeasured = $withOutcome >= AgentLessonEffectService::MIN_TASKS;

        return [
            'deliveries' => $deliveries,
            'helped' => $count(AgentLessonOutcomeEnum::Helped),
            'applied' => $count(AgentLessonOutcomeEnum::Applied),
            'not_helped' => ['total' => array_sum($notHelped), ...$notHelped],
            'tasks_with_outcome' => $withOutcome,
            'useful_tasks' => $useful,
            'useful_share' => $isMeasured ? round($useful / $withOutcome * 100, 1) : null,
            'reported_share' => $deliveries >= AgentLessonEffectService::MIN_TASKS ? round(min($withOutcome, $deliveries) / $deliveries * 100, 1) : null,
            'insufficient_data' => ! $isMeasured,
        ];
    }

    /** A record, or the session of an outcome reported without one. */
    private static function taskKey(\stdClass $row): string
    {
        return (string) $row->task;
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
