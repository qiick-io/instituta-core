<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\BrainResultKindEnum;
use App\Services\AgentLessonService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Summarises brain calls into daily totals that hold no person, key, session or text.
 * Today is refreshed on every run. An earlier day is closed once and never changes again.
 *
 * Small client types can point at one person in a small organisation. Whatever displays
 * `client_type` must apply the three-person minimum first.
 */
final class RollUpBrainUsageAction
{
    public const int AGGREGATE_RETENTION_MONTHS = 25;

    /** Bounds one run after an upgrade or a long outage. The next run continues. */
    public const int MAX_DAYS_PER_RUN = 31;

    private const int CLOSING_DELAY_HOURS = 1;

    private const int READ_BATCH_SIZE = 1000;

    private const int WRITE_BATCH_SIZE = 500;

    private const array OPERATIONS = [
        'instituta_context' => 'context',
        'instituta_search' => 'search',
        'instituta_get' => 'read',
        'instituta_get_section' => 'read',
        'instituta_get_sections' => 'read',
        'instituta_outline' => 'read',
    ];

    private const array EMPTY_ITEM_COUNTS = ['context_hits' => 0, 'search_hits' => 0, 'read_hits' => 0, 'lesson_deliveries' => 0];

    /** @return int The number of days processed. */
    public function execute(): int
    {
        $now = CarbonImmutable::now('UTC');
        $day = $this->firstOpenDay($now);

        for ($days = 0; $day <= $now && $days < self::MAX_DAYS_PER_RUN; $days++) {
            $this->rollUp($day, $now);
            $day = $day->addDay();
        }

        return $days;
    }

    private function firstOpenDay(CarbonImmutable $now): CarbonImmutable
    {
        // Days close in order, so everything up to the last closed day is final.
        $lastClosed = DB::table('brain_usage_days')->whereNotNull('closed_at')->max('day');
        if (is_string($lastClosed)) {
            return CarbonImmutable::parse($lastClosed, 'UTC')->addDay();
        }

        $firstCall = DB::table('contract_calls')->min('called_at');

        return is_string($firstCall)
            ? CarbonImmutable::parse($firstCall, 'UTC')->startOfDay()->max($now->startOfDay()->subMonthsNoOverflow(self::AGGREGATE_RETENTION_MONTHS))
            : $now->startOfDay();
    }

    private function rollUp(CarbonImmutable $day, CarbonImmutable $now): void
    {
        $date = $day->toDateString();
        [$callRows, $itemCounts] = $this->summariseCalls($day);
        $itemRows = $this->itemRows($date, $this->withLessonDeliveries($day, $itemCounts));
        $isClosing = $now >= $day->addDay()->addHours(self::CLOSING_DELAY_HOURS);

        DB::transaction(function () use ($date, $now, $callRows, $itemRows, $isClosing): void {
            // The day's row serialises overlapping runs. A slow run must not reopen a day closed meanwhile.
            DB::table('brain_usage_days')->insertOrIgnore(['day' => $date, 'rolled_up_at' => $now]);
            $state = DB::table('brain_usage_days')->where('day', $date)->lockForUpdate()->first();
            if ($state?->closed_at !== null) {
                return;
            }

            DB::table('brain_call_days')->where('day', $date)->delete();
            DB::table('brain_item_days')->where('day', $date)->delete();
            foreach (array_chunk($callRows, self::WRITE_BATCH_SIZE) as $rows) {
                DB::table('brain_call_days')->insert($rows);
            }
            foreach (array_chunk($itemRows, self::WRITE_BATCH_SIZE) as $rows) {
                DB::table('brain_item_days')->insert($rows);
            }

            DB::table('brain_usage_days')->where('day', $date)
                ->update(['rolled_up_at' => $now, 'closed_at' => $isClosing ? $now : null]);
        }, attempts: 3);
    }

    /**
     * shortcut: today is recomputed in full on every run. Use hourly buckets above 100,000 calls a day.
     *
     * @return array{0: list<array<string, int|string|null>>, 1: array<string, array<string, array<string, int>>>}
     */
    private function summariseCalls(CarbonImmutable $day): array
    {
        $rows = [];
        $items = [];
        /** @var array<string, string|null> $companies Company by product ID, or null when the product is gone. */
        $companies = [];

        foreach ($this->callBatches($day) as $calls) {
            $companies += $this->companies($calls, $companies);

            foreach ($calls as $call) {
                $operation = self::OPERATIONS[$call->tool_or_endpoint];
                $isMeasured = $call->client_type !== null;
                $sections = $call->sections === null ? null : (array) json_decode($call->sections, true);
                $hasAnswer = $isMeasured ? $sections !== null : $call->item_ids !== '[]';
                if ($operation === 'read' && ! $hasAnswer) {
                    continue;
                }

                $productId = $call->target_product_id ?? $call->product_id;
                $companyId = $companies[$productId ?? ''] ?? null;
                $dimensions = [
                    'organisation_id' => $call->organisation_id,
                    'company_id' => $companyId ?? $call->company_id,
                    'product_id' => $companyId === null ? null : $productId,
                    'operation' => $operation,
                    'client_type' => $call->client_type,
                    'activity_type' => $call->activity_type,
                    'top_visibility' => $call->top_visibility,
                ];
                $bucket = hash('xxh128', json_encode($dimensions, JSON_THROW_ON_ERROR));
                $rows[$bucket] ??= [
                    'day' => $day->toDateString(), 'bucket' => $bucket, ...$dimensions, 'calls' => 0, 'tasks' => 0,
                    'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 0,
                    'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
                ];
                $rows[$bucket]['calls']++;
                $rows[$bucket]['tasks'] += (int) $call->is_task_start;
                $rows[$bucket]['governing_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Governing->value);
                $rows[$bucket]['evidence_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Evidence->value);
                $rows[$bucket]['empty_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Empty->value);
                $rows[$bucket]['relevance_measured_calls'] += (int) ($call->is_low_relevance !== null);
                $rows[$bucket]['low_relevance_calls'] += (int) $call->is_low_relevance;

                foreach ($sections ?? [] as $itemId => $anchors) {
                    foreach ($anchors as $anchor) {
                        $items[$itemId][$anchor] ??= self::EMPTY_ITEM_COUNTS;
                        $items[$itemId][$anchor][$operation.'_hits']++;
                    }
                }
            }
        }

        return [array_values($rows), $items];
    }

    /**
     * Seek through the `called_at` index, which InnoDB extends with the primary key.
     *
     * @return iterable<Collection<int, \stdClass>>
     */
    private function callBatches(CarbonImmutable $day): iterable
    {
        $from = $day->toDateTimeString();
        $lastId = Uuid::NIL;

        do {
            $calls = DB::table('contract_calls')
                ->where('called_at', '>=', $from)->where('called_at', '<', $day->addDay()->toDateTimeString())
                ->where(fn ($next) => $next->where('called_at', '>', $from)->orWhere('id', '>', $lastId))
                ->whereIn('tool_or_endpoint', array_keys(self::OPERATIONS))->whereNotNull('organisation_id')
                ->orderBy('called_at')->orderBy('id')->limit(self::READ_BATCH_SIZE)
                ->get(['id', 'called_at', 'tool_or_endpoint', 'organisation_id', 'company_id', 'product_id', 'target_product_id',
                    'client_type', 'activity_type', 'result_kind', 'is_low_relevance', 'top_visibility', 'item_ids', 'sections', 'is_task_start']);

            yield $calls;

            $last = $calls->last();
            $from = $last->called_at ?? $from;
            $lastId = $last->id ?? $lastId;
        } while ($calls->count() === self::READ_BATCH_SIZE);
    }

    /**
     * @param  Collection<int, \stdClass>  $calls
     * @param  array<string, string|null>  $known
     * @return array<string, string|null>
     */
    private function companies(Collection $calls, array $known): array
    {
        $productIds = $calls->map(static fn (\stdClass $call): ?string => $call->target_product_id ?? $call->product_id)
            ->filter()->unique()->reject(static fn (string $id): bool => array_key_exists($id, $known))->values()->all();

        return $productIds === [] ? [] : [
            ...array_fill_keys($productIds, null),
            ...DB::table('products')->whereIn('id', $productIds)->pluck('company_id', 'id')->all(),
        ];
    }

    /**
     * @param  array<string, array<string, array<string, int>>>  $items
     * @return array<string, array<string, array<string, int>>>
     */
    private function withLessonDeliveries(CarbonImmutable $day, array $items): array
    {
        $deliveries = DB::table('agent_lesson_deliveries')->join('agent_lessons', 'agent_lessons.id', '=', 'agent_lesson_deliveries.lesson_id')
            ->where('delivered_at', '>=', $day->toDateTimeString())->where('delivered_at', '<', $day->addDay()->toDateTimeString())
            ->whereNotNull('item_id')->groupBy('item_id')->selectRaw('item_id, count(*) as deliveries')->get();

        foreach ($deliveries as $delivery) {
            $items[$delivery->item_id][AgentLessonService::ANCHOR] = [
                ...($items[$delivery->item_id][AgentLessonService::ANCHOR] ?? self::EMPTY_ITEM_COUNTS),
                'lesson_deliveries' => (int) $delivery->deliveries,
            ];
        }

        return $items;
    }

    /**
     * Deleted items keep no history, so only items that still exist get a row.
     *
     * @param  array<string, array<string, array<string, int>>>  $items
     * @return list<array<string, int|string>>
     */
    private function itemRows(string $date, array $items): array
    {
        $rows = [];
        foreach (array_chunk($items, self::WRITE_BATCH_SIZE, preserve_keys: true) as $batch) {
            $organisations = DB::table('items')->whereIn('id', array_keys($batch))->pluck('organisation_id', 'id');
            foreach ($organisations as $itemId => $organisationId) {
                foreach ($batch[$itemId] as $anchor => $counts) {
                    $rows[] = ['item_id' => $itemId, 'day' => $date, 'anchor' => (string) $anchor, 'organisation_id' => $organisationId, ...$counts];
                }
            }
        }

        return $rows;
    }
}
