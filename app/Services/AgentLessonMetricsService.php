<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\StatsPeriodData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Do lessons work? Repeat errors after approval, useful recalls and graduation, for a period and the one
 * before it. Shared by the lessons view of instituta_stats and the dashboard, so both agree. It returns
 * lesson IDs and counts only: no person, credential, session or lesson text.
 *
 * @phpstan-type RepeatErrors array{count: int, tasks: int, rate: float|null, insufficient_data: bool}
 * @phpstan-type Recalls array{deliveries: int, helped: int, applied: int, not_helped: array{total: int, not_helped: int, repeated: int, new_mistake: int}, tasks_with_outcome: int, useful_tasks: int, useful_share: float|null, reported_share: float|null, insufficient_data: bool}
 * @phpstan-type Graduation array{ready_to_end: int, covered_by_rule: int, fixed_at_source: int, ended_within_days: int, eligible: int, ended_share: float|null, median_days: float|null}
 * @phpstan-type Window array{repeat_errors: RepeatErrors, recalls: Recalls, graduation: Graduation}
 * @phpstan-type LessonRow array{lesson_id: string, activity_type: string, outcome_kind: string, repeat_errors: RepeatErrors, recalls: Recalls}
 */
final readonly class AgentLessonMetricsService
{
    public const int PAGE_SIZE = 50;

    private const int PER_TASKS = 100;

    private const array DELIVERED = [AgentLessonDeliveryStateEnum::Before->value, AgentLessonDeliveryStateEnum::After->value];

    public function __construct(private PerimeterScopeColumnsService $scopeColumns, private AgentLessonCaseService $cases) {}

    /**
     * @return array{period: array{from: string, to: string, days: int}, previous_period: array{from: string, to: string, days: int}, measured_since: string|null, current: Window, previous: Window, lessons: list<LessonRow>, next_cursor: string|null}
     */
    public function metrics(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId, int $offset = 0): array
    {
        $lessons = $this->lessons($perimeter, $productId);
        $ids = $lessons->pluck('id')->all();
        $outcomes = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->whereBetween('recorded_on', [$period->previousFrom, $period->to])
            ->get(['lesson_id', 'task_item_id', 'occurrence_session_id', 'outcome', 'delivery', 'recorded_on'])->groupBy('lesson_id');
        $deliveries = DB::table('brain_item_days')->whereIn('item_id', $lessons->pluck('item_id')->all())->whereBetween('day', [$period->previousFrom, $period->to])
            ->groupBy('item_id', 'day')->selectRaw('item_id, day, sum(lesson_deliveries) as total')->get()->groupBy('item_id');
        $tasks = DB::table('brain_call_days')->whereIn('product_id', $lessons->pluck('product_id')->unique()->values()->all())
            ->whereIn('activity_type', $lessons->pluck('activity_type')->unique()->values()->all())->whereBetween('day', [$period->previousFrom, $period->to])
            ->groupBy('product_id', 'activity_type', 'day')->selectRaw('product_id, activity_type, day, sum(tasks) as total')->get();
        $endings = DB::table('agent_lesson_endings')->whereIn('lesson_id', $ids)->get(['lesson_id', 'ending', 'ended_at'])->keyBy('lesson_id');
        $readyOn = $this->readyDates($lessons);

        $data = ['outcomes' => $outcomes, 'deliveries' => $deliveries, 'tasks' => $tasks, 'endings' => $endings, 'ready_on' => $readyOn];
        [$current, $rows] = $this->window($lessons, $data, $period->from, $period->to);
        [$previous] = $this->window($lessons, $data, $period->previousFrom, $period->previousTo);
        usort($rows, static fn (array $first, array $second): int => [$second['repeat_errors']['count'], $first['lesson_id']] <=> [$first['repeat_errors']['count'], $second['lesson_id']]);

        return [
            'period' => ['from' => $period->from, 'to' => $period->to, 'days' => $period->length],
            'previous_period' => ['from' => $period->previousFrom, 'to' => $period->previousTo, 'days' => $period->length],
            'measured_since' => $lessons->min(static fn (AgentLesson $lesson): ?string => $lesson->approved_at?->toDateString()),
            'current' => $current,
            'previous' => $previous,
            'lessons' => array_slice($rows, $offset, self::PAGE_SIZE),
            'next_cursor' => count($rows) > $offset + self::PAGE_SIZE ? (string) ($offset + self::PAGE_SIZE) : null,
        ];
    }

    /**
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array{outcomes: Collection<array-key, Collection<int, \stdClass>>, deliveries: Collection<array-key, Collection<int, \stdClass>>, tasks: Collection<int, \stdClass>, endings: Collection<array-key, \stdClass>, ready_on: array<string, string>}  $data
     * @return array{0: Window, 1: list<LessonRow>}
     */
    private function window(Collection $lessons, array $data, string $from, string $to): array
    {
        $isInside = static fn (mixed $day): bool => (string) $day >= $from && (string) $day <= $to;
        $rows = [];
        $repeats = 0;
        $deliveries = 0;
        $reports = new Collection;
        foreach ($lessons as $lesson) {
            $outcomes = $data['outcomes']->get($lesson->id) ?? new Collection;
            $lessonRepeats = $this->repeats($lesson, $outcomes, $isInside);
            $lessonReports = $outcomes->filter(static fn (\stdClass $row): bool => $isInside($row->recorded_on) && in_array($row->delivery, self::DELIVERED, true))->values();
            $lessonDeliveries = (int) ($data['deliveries']->get($lesson->item_id) ?? new Collection)->filter(static fn (\stdClass $row): bool => $isInside($row->day))->sum('total');
            $rows[] = [
                'lesson_id' => $lesson->id, 'activity_type' => $lesson->activity_type, 'outcome_kind' => $lesson->outcome_kind,
                'repeat_errors' => self::repeatErrors($lessonRepeats, $this->taskCount($data['tasks'], $lesson->product_id, $lesson->activity_type, $isInside)),
                'recalls' => self::recalls($lessonDeliveries, $lessonReports),
            ];
            $repeats += $lessonRepeats;
            $deliveries += $lessonDeliveries;
            $reports = $reports->concat($lessonReports);
        }
        // Summed counts over the summed tasks of each product and activity once, never an average of rates.
        $tasks = 0;
        foreach ($lessons->unique(static fn (AgentLesson $lesson): string => $lesson->product_id.'|'.$lesson->activity_type) as $lesson) {
            $tasks += $this->taskCount($data['tasks'], $lesson->product_id, $lesson->activity_type, $isInside);
        }

        return [[
            'repeat_errors' => self::repeatErrors($repeats, $tasks),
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
            ->orderBy('id')->get(['id', 'item_id', 'product_id', 'activity_type', 'outcome_kind', 'approved_at']);
        $itemIds = array_values($lessons->pluck('item_id')->map(static fn (mixed $id): string => (string) $id)->all());
        $visible = $itemIds === [] ? collect() : Item::query()->withinPerimeter($perimeter)->whereIn('items.id', $itemIds)->pluck('items.id')->flip();
        $hidden = array_flip($this->cases->hiddenItemIds($perimeter, $itemIds));

        return $lessons->filter(static fn (AgentLesson $lesson): bool => $visible->has((string) $lesson->item_id) && ! isset($hidden[(string) $lesson->item_id]))->values();
    }

    /**
     * Distinct tasks, after the approval date, that repeated the mistake: a case merged into the lesson
     * or a repeated report. One task counts once even when both happen.
     *
     * @param  Collection<int, \stdClass>  $outcomes
     */
    private function repeats(AgentLesson $lesson, Collection $outcomes, \Closure $isInside): int
    {
        $approvedOn = (string) $lesson->approved_at?->toDateString();

        return $outcomes->filter(static fn (\stdClass $row): bool => $row->outcome === AgentLessonOutcomeEnum::Repeated->value
            && $isInside($row->recorded_on) && (string) $row->recorded_on >= $approvedOn)
            ->map(static fn (\stdClass $row): string => self::taskKey($row))->unique()->count();
    }

    /** @param Collection<int, \stdClass> $tasks */
    private function taskCount(Collection $tasks, string $productId, string $activity, \Closure $isInside): int
    {
        return (int) $tasks->filter(static fn (\stdClass $row): bool => $row->product_id === $productId && $row->activity_type === $activity && $isInside($row->day))->sum('total');
    }

    /**
     * The day a lesson became ready to end: its third separate case and a better result reported.
     * shortcut: derived from the case dates, as readiness is computed and not stored. Store a dated transition if readiness gets more conditions.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @return array<string, string>
     */
    private function readyDates(Collection $lessons): array
    {
        $ids = array_values($lessons->pluck('id')->all());
        $cases = $this->cases->rowsOf($ids);
        $helped = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $ids)->where('outcome', AgentLessonOutcomeEnum::Helped->value)
            ->groupBy('lesson_id')->selectRaw('lesson_id, min(recorded_on) as first_on')->pluck('first_on', 'lesson_id');
        $dates = [];
        foreach ($lessons as $lesson) {
            $third = ($cases->get($lesson->id) ?? new Collection)
                ->map(static fn (\stdClass $case): string => (string) ($case->recorded_on ?? $lesson->approved_at?->toDateString()))
                ->sort()->values()->get(AgentLessonEndingService::MIN_CASES - 1);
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
            'ended_share' => $result['eligible'] === 0 ? null : round($result['ended_within_days'] / $result['eligible'] * 100, 1),
            'median_days' => $median === null ? null : round((float) $median, 1),
        ];
    }

    /** @return RepeatErrors */
    private static function repeatErrors(int $count, int $tasks): array
    {
        $isMeasured = $tasks >= AgentLessonEffectService::MIN_TASKS;

        return ['count' => $count, 'tasks' => $tasks, 'rate' => $isMeasured ? round($count / $tasks * self::PER_TASKS, 2) : null, 'insufficient_data' => ! $isMeasured];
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
        return $row->task_item_id ?? 'session:'.($row->occurrence_session_id ?? '');
    }
}
