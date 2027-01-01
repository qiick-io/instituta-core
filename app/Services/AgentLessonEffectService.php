<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Models\AgentLesson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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

    private const int LESSON_LIMIT = 50;

    private const int MAX_WINDOW_DAYS = 90;

    // 95% two-sided normal quantile.
    private const float Z = 1.96;

    public function __construct(private AgentLessonCaseService $cases) {}

    /**
     * @return array{
     *     lessons: list<array{id: string, activity: string, before: array{repeats: int, tasks: int}|null, after: array{repeats: int, tasks: int}, new_mistakes: int, deliveries: int}>,
     *     lessons_total: int,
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
     *     lessons_total: int,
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
        $query = AgentLesson::query()->where('agent_lessons.product_id', $productId)->whereNotNull('native_revision_id')->whereNotNull('approved_at');
        $mistakes = (clone $query)->where('outcome_kind', 'mistake')->select('id');
        $reported = DB::table('agent_lesson_outcomes')->where('outcome', AgentLessonOutcomeEnum::Repeated->value);
        $afterApproval = (clone $reported)->join('agent_lessons', 'agent_lessons.id', '=', 'agent_lesson_outcomes.lesson_id')
            ->whereIn('agent_lesson_outcomes.lesson_id', $mistakes)->whereRaw('recorded_on > date(agent_lessons.approved_at)');
        $knownRepeats = $this->totalled(clone $afterApproval, $productId, 'agent_lesson_outcomes')->where('delivery', '<>', AgentLessonDeliveryStateEnum::Unknown->value);
        $known = $knownRepeats->selectRaw('count(*) as repeats, count(distinct task_item_id) as records, count(distinct coalesce(agent_session_id, task_item_id)) as sessions')
            ->selectRaw('sum(case when delivery = ? then 1 else 0 end) as delivered_before', [AgentLessonDeliveryStateEnum::Before->value])->first();
        $tasks = DB::table('brain_call_days')->where('product_id', $productId);
        $lessons = $query->leftJoin('agent_lesson_endings', 'agent_lesson_endings.lesson_id', '=', 'agent_lessons.id')
            ->select('agent_lessons.*', 'agent_lesson_endings.ending', 'agent_lesson_endings.ended_at')
            ->lazyById(column: 'agent_lessons.id', alias: 'id');

        $rows = [];
        $pooled = ['before' => ['repeats' => 0, 'tasks' => 0], 'after' => ['repeats' => 0, 'tasks' => 0], 'lessons' => 0];
        $delivery = array_replace(
            array_fill_keys(array_column(AgentLessonDeliveryStateEnum::cases(), 'value'), 0),
            $afterApproval->groupBy('delivery')->selectRaw('delivery, count(*) as total')->pluck('total', 'delivery')->map(static fn (mixed $total): int => (int) $total)->all(),
        );
        $states = ['active' => 0, 'suspended' => 0, 'expired' => 0, ...array_fill_keys(array_column(AgentLessonEndingEnum::cases(), 'value'), 0)];
        $totalLessons = 0;
        $endings = ['eligible' => 0, 'ended' => 0, 'waiting' => 0];
        foreach ($lessons as $lesson) {
            $ending = $lesson->getAttribute('ending');
            $endedAt = $lesson->getAttribute('ended_at');
            $states[match (true) {
                $ending !== null => $ending,
                ! $lesson->expires_at->isFuture() => 'expired',
                $lesson->suspended_at !== null => 'suspended',
                default => 'active',
            }]++;
            $this->countEnding($lesson, $endedAt === null ? null : CarbonImmutable::parse($endedAt, 'UTC'), $today, $endings);
            if ($lesson->outcome_kind !== 'mistake') {
                continue;
            }

            $totalLessons++;
            $repeats = (clone $reported)->where('lesson_id', $lesson->id)->select('counted_on', 'agent_session_id');
            $earlier = DB::table('agent_lesson_occurrences')->where('lesson_id', $lesson->id)->where('is_origin', false)
                ->select('counted_on', 'agent_session_id');
            $days = $this->totalled(DB::query()->fromSub($repeats->unionAll($earlier), 'cases'), $productId);
            $approved = CarbonImmutable::instance($lesson->approved_at ?? $today)->startOfDay();
            // A lesson that expired or ended can no longer prevent anything.
            $last = min($today, $approved->addDays(self::MAX_WINDOW_DAYS), CarbonImmutable::instance($lesson->expires_at)->startOfDay(),
                $endedAt === null ? $today : CarbonImmutable::parse($endedAt, 'UTC')->startOfDay());
            $length = max(0, (int) $approved->diffInDays($last));
            $sameActivity = (clone $tasks)->where('activity_type', $lesson->activity_type);
            $after = $this->window($days, $sameActivity, $approved->addDay(), $approved->addDays($length));
            // Before approval only drafts from signals count further cases, and older ones without a date.
            $hasDatedOrigin = $lesson->draft_signal !== null && DB::table('agent_lesson_occurrences')
                ->where('lesson_id', $lesson->id)->where('is_origin', true)->whereNotNull('recorded_on')->exists();
            $before = $hasDatedOrigin ? $this->window($days, $sameActivity, $approved->subDays($length), $approved->subDay()) : null;
            if (count($rows) < self::LESSON_LIMIT) {
                $rows[] = [
                    'id' => $lesson->id, 'activity' => $lesson->activity_type, 'before' => $before, 'after' => $after,
                    'new_mistakes' => DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->where('outcome', AgentLessonOutcomeEnum::NewMistake->value)->count(),
                    'deliveries' => (int) DB::table('brain_item_days')->where('item_id', $lesson->item_id)->sum('lesson_deliveries'),
                ];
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
            'lessons' => $rows,
            'lessons_total' => $totalLessons,
            'pooled' => $pooled,
            'delivery' => $delivery,
            'delivered_before' => [
                'before' => (int) ($known->delivered_before ?? 0),
                'repeats' => (int) ($known->repeats ?? 0),
                'tasks' => min((int) ($known->records ?? 0), (int) ($known->sessions ?? 0)),
            ],
            'states' => $states,
            'endings' => $endings,
            'tasks' => ['all' => (int) $tasks->sum('tasks'), 'with_activity' => (int) $tasks->whereNotNull('activity_type')->sum('tasks')],
        ];
    }

    /**
     * A task enters the rate only after the task start reaches the hourly rollup.
     *
     * @param  'cases'|'agent_lesson_outcomes'  $table
     */
    private function totalled(Builder $cases, string $productId, string $table = 'cases'): Builder
    {
        return $cases->whereNotNull($table.'.counted_on')
            ->whereNotExists(DB::table('contract_calls')->where('is_task_start', true)->whereNull('rolled_up_at')
                ->where(fn (Builder $waiting) => $waiting->whereColumn('contract_calls.agent_session_id', $table.'.agent_session_id')
                    ->orWhere(fn (Builder $unlinked) => $unlinked->whereNull($table.'.agent_session_id')
                        ->where('contract_calls.target_product_id', $productId)->whereRaw('date(contract_calls.called_at) = '.$table.'.counted_on'))));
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
        $third = $this->cases->thirdCaseOn($lesson);
        if ($third === null) {
            return;
        }
        $deadline = CarbonImmutable::parse($third, 'UTC')->addDays(self::ENDING_DAYS);
        $isEndedInTime = $ended !== null && $ended->startOfDay() <= $deadline;
        $endings[$isEndedInTime || $today > $deadline ? 'eligible' : 'waiting']++;
        $endings['ended'] += (int) $isEndedInTime;
    }

    /** @return array{repeats: int, tasks: int} */
    private function window(Builder $days, Builder $tasks, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $range = [$first->toDateString(), $last->toDateString()];

        return [
            'repeats' => (clone $days)->whereBetween('counted_on', $range)->count(),
            'tasks' => (int) (clone $tasks)->whereBetween('day', $range)->sum('tasks'),
        ];
    }
}
