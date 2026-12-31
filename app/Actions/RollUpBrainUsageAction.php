<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\BrainCallUsageData;
use App\Enums\BrainResultKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Services\BrainResponseRollupService;
use App\Services\BrainUsageTotalsService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Adds each brain call to the daily totals exactly once, whenever it arrives. The totals hold no
 * person, key, session or text.
 *
 * Small client types can point at one person in a small organisation. Whatever displays
 * `client_type` must first apply the groups of `RefreshClientTypeGroupsAction`.
 */
final class RollUpBrainUsageAction
{
    /** Bounds the memory and the locks of one transaction. */
    public const int BATCH_SIZE = 500;

    private const int TRANSACTION_ATTEMPTS = 3;

    public const array OPERATIONS = [
        'instituta_context' => 'context',
        'instituta_search' => 'search',
        'instituta_get' => 'read',
        'instituta_get_section' => 'read',
        'instituta_get_sections' => 'read',
        'instituta_outline' => 'read',
    ];

    /** The tools of an operation that counts only when it found something. */
    public const string ANSWERED_OPERATION = 'read';

    public function __construct(
        private readonly BrainUsageTotalsService $totals,
        private readonly BrainResponseRollupService $responses,
        private readonly RecordAgentLessonDeliveryAction $deliveries = new RecordAgentLessonDeliveryAction,
    ) {}

    /** @return int The number of calls processed. */
    public function execute(): int
    {
        $processed = 0;
        foreach (DB::table('organisations')->orderBy('id')->pluck('id') as $organisationId) {
            do {
                $batch = $this->runBatch($organisationId);
                $processed += $batch;
            } while ($batch === self::BATCH_SIZE);
            // A lesson delivery whose total failed after its claim committed waits here, before its session expires.
            while ($this->deliveries->countPending($organisationId) === RecordAgentLessonDeliveryAction::COUNT_BATCH_SIZE) {
                continue;
            }
        }

        return $processed;
    }

    /** InnoDB range locks can obstruct inserts even when the rollup only needs existing rows. */
    private function runBatch(string $organisationId): int
    {
        $connection = DB::connection();
        $rollUp = fn (): int => $this->rollUpBatch($organisationId);
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) || $connection->transactionLevel() > 0) {
            return $connection->transaction($rollUp, attempts: self::TRANSACTION_ATTEMPTS);
        }

        return retry(self::TRANSACTION_ATTEMPTS, static function () use ($connection, $rollUp): int {
            // This applies to the next transaction only. Each retry needs its own setting.
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

            return $connection->transaction($rollUp);
        }, when: app(ConcurrencyErrorDetector::class)->causedByConcurrencyError(...));
    }

    /** Lock order: organisation, calls, items, totals. */
    private function rollUpBatch(string $organisationId): int
    {
        $this->totals->shareOrganisation($organisationId);
        $organisationCalls = DB::table('contract_calls')->where('organisation_id', $organisationId);
        $ids = (clone $organisationCalls)->whereNull('rolled_up_at')
            ->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->all();
        if (count($ids) < self::BATCH_SIZE) {
            // A worker on the previous build may have counted usage while leaving response history pending.
            $ids = [...$ids, ...$organisationCalls->whereNotNull('rolled_up_at')
                ->whereNull('response_repeated_items')->whereNotNull('response_token_estimate')
                ->orderBy('id')->limit(self::BATCH_SIZE - count($ids))->pluck('id')->all()];
        }
        if ($ids === []) {
            return 0;
        }

        $batch = DB::table('contract_calls')->whereIn('id', $ids);
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // Both statements need point lookups. A full InnoDB index scan locks gaps and blocks
            // new audit inserts. Laravel's forceIndex() only emits the hint on SELECT.
            $batch->from(new class implements Expression
            {
                public function getValue(Grammar $grammar): string
                {
                    return $grammar->wrapTable('contract_calls').' FORCE INDEX (PRIMARY)';
                }
            });
        }

        // An overlapping run rechecks the markers under the same point locks.
        $calls = (clone $batch)->orderBy('id')->lockForUpdate()
            ->get(['id', 'called_at', 'tool_or_endpoint', 'organisation_id', 'company_id', 'product_id', 'target_product_id',
                'client_type', 'activity_type', 'result_kind', 'is_low_relevance', 'top_visibility', 'item_ids', 'sections', 'omitted_item_ids', 'is_task_start',
                'agent_session_id', 'rolled_up_at', 'response_token_estimate', 'response_omitted_count', 'response_has_session',
                'response_release', 'response_visibility', 'response_repeated_items']);

        $companies = $this->companiesByProduct($calls);
        $erased = DB::table('offboarding_requests')->where('status', OffboardingStatusEnum::Erased->value)
            ->whereIn('company_id', [...array_values($companies), ...$calls->pluck('company_id')->filter()->unique()])->pluck('company_id')->flip();
        $firstKeptDay = BrainUsageTotalsService::firstKeptDay();
        [$callRows, $itemHits] = $this->summarise($calls->whereNull('rolled_up_at'), $companies, $erased, $firstKeptDay);
        $this->totals->addCalls($callRows);
        $this->totals->addItems($this->itemRows($itemHits));
        foreach ($this->responses->add($calls, $companies, $erased, $firstKeptDay) as $repeatedItems => $callIds) {
            (clone $batch)->whereIn('id', $callIds)->update(['response_repeated_items' => $repeatedItems]);
        }
        $batch->whereNull('rolled_up_at')->update(['rolled_up_at' => now()]);

        return count($ids);
    }

    /**
     * @param  Collection<int, \stdClass>  $calls
     * @param  array<string, string>  $companies
     * @param  Collection<string, int>  $erased
     * @return array{0: list<array<string, int|string|null>>, 1: array<string, array<string, array<string, array<string, int>>>>}
     */
    private function summarise(Collection $calls, array $companies, Collection $erased, string $firstKeptDay): array
    {
        $rows = [];
        $items = [];

        foreach ($calls as $call) {
            $operation = self::OPERATIONS[$call->tool_or_endpoint] ?? null;
            $productId = $call->target_product_id ?? $call->product_id;
            $companyId = $companies[$productId ?? ''] ?? null;
            $sections = $call->sections === null ? null : (array) json_decode($call->sections, true);
            // Calls from before this history have no client type and no sections.
            $hasAnswer = $call->client_type === null ? $call->item_ids !== '[]' : $sections !== null;
            // A request that was still running can record its call after its client was erased.
            if ($operation === null || ($operation === self::ANSWERED_OPERATION && ! $hasAnswer) || $erased->has($companyId ?? $call->company_id ?? '')) {
                continue;
            }

            $day = CarbonImmutable::parse($call->called_at, 'UTC')->toDateString();
            if ($day < $firstKeptDay) {
                continue;
            }

            $dimensions = [
                'day' => $day,
                'organisation_id' => $call->organisation_id,
                'company_id' => $companyId ?? $call->company_id,
                'product_id' => $companyId === null ? null : $productId,
                'operation' => $operation,
                'client_type' => $call->client_type,
                'activity_type' => $call->activity_type,
                'top_visibility' => $call->top_visibility,
            ];
            $bucket = hash('xxh128', json_encode($dimensions, JSON_THROW_ON_ERROR));
            $rows[$bucket] ??= [...$dimensions, 'bucket' => $bucket, ...BrainUsageTotalsService::NO_CALLS];
            $rows[$bucket]['calls']++;
            $rows[$bucket]['tasks'] += (int) $call->is_task_start;
            $rows[$bucket]['governing_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Governing->value);
            $rows[$bucket]['evidence_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Evidence->value);
            $rows[$bucket]['empty_calls'] += (int) ($call->result_kind === BrainResultKindEnum::Empty->value);
            $rows[$bucket]['relevance_measured_calls'] += (int) ($call->is_low_relevance !== null);
            $rows[$bucket]['low_relevance_calls'] += (int) $call->is_low_relevance;

            foreach ($sections ?? [] as $itemId => $sectionKeys) {
                foreach ($sectionKeys as $sectionKey) {
                    // The marker is for context replay. It is not a section read.
                    if ($sectionKey === BrainCallUsageData::RESOLVED_SUMMARY) {
                        continue;
                    }
                    $items[$itemId][$day][$sectionKey] ??= BrainUsageTotalsService::NO_ITEM_HITS;
                    $items[$itemId][$day][$sectionKey][$operation.'_hits']++;
                }
            }

            $omittedItems = $call->omitted_item_ids === null ? [] : (array) json_decode($call->omitted_item_ids, true);
            foreach ($omittedItems as $itemId) {
                $items[$itemId][$day][BrainCallUsageData::WHOLE_ITEM] ??= BrainUsageTotalsService::NO_ITEM_HITS;
                $items[$itemId][$day][BrainCallUsageData::WHOLE_ITEM]['omitted_hits']++;
            }
        }

        return [array_values($rows), $items];
    }

    /**
     * @param  Collection<int, \stdClass>  $calls
     * @return array<string, string>
     */
    private function companiesByProduct(Collection $calls): array
    {
        return DB::table('products')
            ->whereIn('id', $calls->map(static fn (\stdClass $call): ?string => $call->target_product_id ?? $call->product_id)->filter()->unique())
            ->pluck('company_id', 'id')->all();
    }

    /**
     * Deleted items keep no history. The shared lock keeps the others until their totals are written.
     *
     * @param  array<string, array<string, array<string, array<string, int>>>>  $items
     * @return list<array<string, int|string|null>>
     */
    private function itemRows(array $items): array
    {
        $rows = [];
        $organisations = DB::table('items')->whereIn('id', array_keys($items))->orderBy('id')->sharedLock()->pluck('organisation_id', 'id');
        foreach ($organisations as $itemId => $organisationId) {
            foreach ($items[$itemId] as $day => $sections) {
                foreach ($sections as $sectionKey => $hits) {
                    // PHP turns an all-digit key into an integer.
                    $rows[] = ['item_id' => $itemId, 'day' => $day, 'section_key' => (string) $sectionKey, 'organisation_id' => $organisationId, ...$hits];
                }
            }
        }

        return $rows;
    }
}
