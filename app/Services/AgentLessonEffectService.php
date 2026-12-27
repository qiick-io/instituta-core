<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Models\AgentLesson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Measures the published lessons of one product from reported repeats and counted tasks. It reads
 * no person: tasks are daily totals. A repeat enters a rate only when its own task is in them.
 */
final readonly class AgentLessonEffectService
{
    /** Below this many tasks in a window, only counts are shown. */
    public const int MIN_TASKS = 20;

    public const int ENDING_DAYS = 30;

    private const int MAX_WINDOW_DAYS = 90;

    // 95% two-sided normal quantile.
    private const float Z = 1.96;

    public function __construct(private AgentLessonCaseService $cases) {}

    /**
     * @return array{
     *     lessons: list<array{id: string, activity: string, before: array{repeats: int, tasks: int}|null, after: array{repeats: int, tasks: int}, new_mistakes: int, deliveries: int}>,
     *     pooled: array{before: array{repeats: int, tasks: int}, after: array{repeats: int, tasks: int}, lessons: int},
     *     delivery: array<string, int>,
     *     delivered_before: array{before: int, repeats: int, tasks: int},
     *     states: array<string, int>,
     *     endings: array{eligible: int, ended: int, waiting: int},
     *     tasks: array{all: int, with_activity: int}
     * }
     */
    public function forProduct(string $productId): array
    {
        // One snapshot: pruning and the hourly totals must not change between the reads.
        return DB::transaction(function () use ($productId): array {
            // PostgreSQL takes a new snapshot per statement by default.
            if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('set transaction isolation level repeatable read');
            }

            return $this->measure($productId);
        });
    }

    /**
     * @return array{
     *     lessons: list<array{id: string, activity: string, before: array{repeats: int, tasks: int}|null, after: array{repeats: int, tasks: int}, new_mistakes: int, deliveries: int}>,
     *     pooled: array{before: array{repeats: int, tasks: int}, after: array{repeats: int, tasks: int}, lessons: int},
     *     delivery: array<string, int>,
     *     delivered_before: array{before: int, repeats: int, tasks: int},
     *     states: array<string, int>,
     *     endings: array{eligible: int, ended: int, waiting: int},
     *     tasks: array{all: int, with_activity: int}
     * }
     */
    private function measure(string $productId): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $lessons = AgentLesson::query()->where('product_id', $productId)->whereNotNull('native_revision_id')
            ->whereNotNull('approved_at')->orderBy('id')->get();
        $endedOn = DB::table('agent_lesson_endings')->whereIn('lesson_id', $lessons->pluck('id'))->get()->keyBy('lesson_id');
        $outcomes = DB::table('agent_lesson_outcomes')->whereIn('lesson_id', $lessons->pluck('id'))->get()->groupBy('lesson_id');
        $earlier = DB::table('agent_lesson_occurrences')->whereIn('lesson_id', $lessons->pluck('id'))->where('is_origin', false)->get()->groupBy('lesson_id');
        // The totals follow hourly. Read what they still miss first, so a rate never has a repeat without its task.
        $pending = DB::table('contract_calls')->where('is_task_start', true)->whereNull('rolled_up_at')
            ->whereIn('agent_session_id', $outcomes->flatten(1)->concat($earlier->flatten(1))->pluck('agent_session_id')->filter()->unique())
            ->pluck('agent_session_id')->flip();
        // A pruned session leaves no link to its call. Until every task of that day is totalled, its case waits too.
        $pendingDays = DB::table('contract_calls')->where('target_product_id', $productId)->where('is_task_start', true)->whereNull('rolled_up_at')
            ->selectRaw('distinct date(called_at) as day')->pluck('day')->flip();
        $dated = DB::table('agent_lesson_occurrences')->whereIn('lesson_id', $lessons->pluck('id'))->where('is_origin', true)
            ->whereNotNull('recorded_on')->pluck('lesson_id')->flip();
        $deliveries = DB::table('brain_item_days')->whereIn('item_id', $lessons->pluck('item_id'))->groupBy('item_id')
            ->selectRaw('item_id, sum(lesson_deliveries) as total')->pluck('total', 'item_id');
        $tasks = DB::table('brain_call_days')->where('product_id', $productId)->groupBy('activity_type', 'day')
            ->selectRaw('activity_type, day, sum(tasks) as total')->get();

        $rows = [];
        $pooled = ['before' => ['repeats' => 0, 'tasks' => 0], 'after' => ['repeats' => 0, 'tasks' => 0], 'lessons' => 0];
        $delivery = array_fill_keys(array_column(AgentLessonDeliveryStateEnum::cases(), 'value'), 0);
        $states = ['active' => 0, 'suspended' => 0, 'expired' => 0, ...array_fill_keys(array_column(AgentLessonEndingEnum::cases(), 'value'), 0)];
        $repeatedTasks = ['records' => [], 'sessions' => []];
        $deliveredBefore = ['before' => 0, 'repeats' => 0];
        $endings = ['eligible' => 0, 'ended' => 0, 'waiting' => 0];
        foreach ($lessons as $lesson) {
            $ending = $endedOn->get($lesson->id);
            $states[match (true) {
                $ending !== null => $ending->ending,
                ! $lesson->expires_at->isFuture() => 'expired',
                $lesson->suspended_at !== null => 'suspended',
                default => 'active',
            }]++;
            $this->countEnding($lesson, $ending === null ? null : CarbonImmutable::parse($ending->ended_at, 'UTC'), $today, $endings);
            if ($lesson->outcome_kind !== 'mistake') {
                continue;
            }

            $reported = $outcomes->get($lesson->id) ?? new Collection;
            $repeats = $reported->where('outcome', AgentLessonOutcomeEnum::Repeated->value);
            $isTotalled = static fn (\stdClass $case): bool => $case->counted_on !== null
                && ! ($case->agent_session_id === null ? $pendingDays->has($case->counted_on) : $pending->has($case->agent_session_id));
            $days = $repeats->concat($earlier->get($lesson->id) ?? [])->filter($isTotalled)->pluck('counted_on');
            $approved = CarbonImmutable::instance($lesson->approved_at ?? $today)->startOfDay();
            // A lesson that expired or ended can no longer prevent anything.
            $last = min($today, $approved->addDays(self::MAX_WINDOW_DAYS), CarbonImmutable::instance($lesson->expires_at)->startOfDay(),
                $ending === null ? $today : CarbonImmutable::parse($ending->ended_at, 'UTC')->startOfDay());
            $length = max(0, (int) $approved->diffInDays($last));
            $sameActivity = $tasks->where('activity_type', $lesson->activity_type);
            $after = $this->window($days, $sameActivity, $approved->addDay(), $approved->addDays($length));
            // Before approval only drafts from signals count further cases, and older ones without a date.
            $before = $lesson->draft_signal === null || ! $dated->has($lesson->id) ? null
                : $this->window($days, $sameActivity, $approved->subDays($length), $approved->subDay());
            $rows[] = [
                'id' => $lesson->id, 'activity' => $lesson->activity_type, 'before' => $before, 'after' => $after,
                'new_mistakes' => $reported->where('outcome', AgentLessonOutcomeEnum::NewMistake->value)->count(),
                'deliveries' => (int) ($deliveries[$lesson->item_id] ?? 0),
            ];
            foreach ($repeats->where('recorded_on', '>', $approved->toDateString()) as $repeat) {
                $delivery[$repeat->delivery]++;
                if ($isTotalled($repeat) && $repeat->delivery !== AgentLessonDeliveryStateEnum::Unknown->value) {
                    $deliveredBefore['repeats']++;
                    // One task can repeat several mistakes, and several workers can share one. Take the smaller count.
                    $task = $repeat->task_item_id ?? 'session:'.$repeat->occurrence_session_id;
                    $repeatedTasks['records'][$task] = true;
                    $repeatedTasks['sessions'][$repeat->agent_session_id ?? $task] = true;
                    $deliveredBefore['before'] += (int) ($repeat->delivery === AgentLessonDeliveryStateEnum::Before->value);
                }
            }
            if ($before !== null && $before['tasks'] >= self::MIN_TASKS && $after['tasks'] >= self::MIN_TASKS) {
                $pooled['lessons']++;
                foreach (['before' => $before, 'after' => $after] as $period => $window) {
                    $pooled[$period]['repeats'] += $window['repeats'];
                    $pooled[$period]['tasks'] += $window['tasks'];
                }
            }
        }

        return [
            'lessons' => $rows, 'pooled' => $pooled, 'delivery' => $delivery, 'delivered_before' => [...$deliveredBefore, 'tasks' => min(array_map(count(...), $repeatedTasks))], 'states' => $states, 'endings' => $endings,
            'tasks' => ['all' => (int) $tasks->sum('total'), 'with_activity' => (int) $tasks->whereNotNull('activity_type')->sum('total')],
        ];
    }

    /**
     * Wilson score interval of a rate, which stays inside 0 to 1 for small samples.
     *
     * @return array{float, float}
     */
    public static function interval(int $hits, int $total): array
    {
        $rate = min(1.0, $hits / $total);
        $square = self::Z ** 2;
        $centre = ($rate + $square / (2 * $total)) / (1 + $square / $total);
        $margin = self::Z / (1 + $square / $total) * sqrt($rate * (1 - $rate) / $total + $square / (4 * $total ** 2));

        return [max(0.0, $centre - $margin), min(1.0, $centre + $margin)];
    }

    /**
     * A lesson counts from its third separate case. While its 30 days run and it is open, it waits.
     *
     * @param  array{eligible: int, ended: int, waiting: int}  $endings
     */
    private function countEnding(AgentLesson $lesson, ?CarbonImmutable $ended, CarbonImmutable $today, array &$endings): void
    {
        // Cases from before the dates were recorded count from the approval.
        $third = $this->cases->rows($lesson->id)->map(static fn (\stdClass $case): string => $case->recorded_on ?? (string) $lesson->approved_at?->toDateString())
            ->sort()->values()->get(AgentLessonEndingService::MIN_CASES - 1);
        if ($third === null) {
            return;
        }
        $deadline = CarbonImmutable::parse($third, 'UTC')->addDays(self::ENDING_DAYS);
        $isEndedInTime = $ended !== null && $ended->startOfDay() <= $deadline;
        $endings[$isEndedInTime || $today > $deadline ? 'eligible' : 'waiting']++;
        $endings['ended'] += (int) $isEndedInTime;
    }

    /**
     * @param  Collection<int, mixed>  $days
     * @param  Collection<int, \stdClass>  $tasks
     * @return array{repeats: int, tasks: int}
     */
    private function window(Collection $days, Collection $tasks, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $isInside = static fn (mixed $day): bool => $day >= $first->toDateString() && $day <= $last->toDateString();

        return [
            'repeats' => $days->filter($isInside)->count(),
            'tasks' => (int) $tasks->filter(static fn (\stdClass $row): bool => $isInside($row->day))->sum('total'),
        ];
    }
}
