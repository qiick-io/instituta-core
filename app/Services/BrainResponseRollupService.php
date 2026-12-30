<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Counts response sizes and repeat item references off the MCP request path. */
final readonly class BrainResponseRollupService
{
    private const array READ_OPERATIONS = ['instituta_get', 'instituta_get_section', 'instituta_get_sections'];

    public function __construct(private BrainUsageTotalsService $totals) {}

    /**
     * @param  Collection<int, stdClass>  $calls  Locked contract calls, possibly already counted by another run.
     * @param  array<string, string>  $companies  Company IDs by product.
     * @param  Collection<string, int>  $erased  Company IDs erased before the batch started.
     * @return array<int, list<string>> Audited call IDs grouped by repeat count.
     */
    public function add(Collection $calls, array $companies, Collection $erased, string $firstKeptDay): array
    {
        $measured = $calls->whereNotNull('response_token_estimate')->whereNull('response_repeated_items')->keyBy('id');
        $repeatedByCall = $this->repeatedItems($measured);
        $rows = [];
        $callIdsByRepeatCount = [];
        foreach ($measured as $call) {
            $repeatedItems = $repeatedByCall[$call->id] ?? 0;
            $callIdsByRepeatCount[$repeatedItems][] = $call->id;
            $productId = $call->target_product_id ?? $call->product_id;
            $companyId = $companies[$productId ?? ''] ?? null;
            $day = CarbonImmutable::parse($call->called_at, 'UTC')->toDateString();
            if ($day < $firstKeptDay || $erased->has($companyId ?? $call->company_id ?? '')) {
                continue;
            }

            $dimensions = [
                'day' => $day,
                'organisation_id' => $call->organisation_id,
                'company_id' => $companyId ?? $call->company_id,
                'product_id' => $companyId === null ? null : $productId,
                'tool' => in_array($call->tool_or_endpoint, self::READ_OPERATIONS, true) ? 'instituta_read' : $call->tool_or_endpoint,
                'has_session' => (int) $call->response_has_session,
                'release_label' => $call->response_release,
                'top_visibility' => $call->response_visibility,
                'token_estimate' => (int) $call->response_token_estimate,
            ];
            $bucket = hash('xxh128', json_encode($dimensions, JSON_THROW_ON_ERROR));
            $rows[$bucket] ??= [...$dimensions, 'bucket' => $bucket, ...BrainUsageTotalsService::NO_RESPONSES];
            $deliveredItems = count(self::itemIds($call));
            $rows[$bucket]['calls']++;
            $rows[$bucket]['session_delivered_items'] += $call->agent_session_id === null ? 0 : $deliveredItems;
            $rows[$bucket]['repeated_items'] += $repeatedItems;
            if ($call->response_omitted_count !== null) {
                $rows[$bucket]['omitted_items'] += (int) $call->response_omitted_count;
                $rows[$bucket]['omission_candidates'] += $deliveredItems + (int) $call->response_omitted_count;
            }
        }
        $this->totals->addResponses(array_values($rows));

        return $callIdsByRepeatCount;
    }

    /**
     * Measure distinct item references previously recorded for the same validated session.
     * The session itself expires, leaving only counts in the statistics.
     *
     * @param  Collection<string, stdClass>  $measured
     * @return array<string, int>
     */
    private function repeatedItems(Collection $measured): array
    {
        $sessions = $measured->pluck('agent_session_id')->filter()->unique()->values();
        if ($sessions->isEmpty()) {
            return [];
        }

        $calls = DB::table('contract_calls')->whereIn('agent_session_id', $sessions)
            ->whereNotNull('response_token_estimate')->where('called_at', '<=', $measured->max('called_at'))
            ->orderBy('agent_session_id')->orderBy('called_at')->orderBy('id')
            ->select(['id', 'agent_session_id', 'item_ids'])->cursor();
        $seen = [];
        $repeated = [];
        $session = null;
        foreach ($calls as $call) {
            if ($call->agent_session_id !== $session) {
                $session = $call->agent_session_id;
                $seen = [];
            }
            $itemIds = self::itemIds($call);
            if ($measured->has($call->id)) {
                $repeated[$call->id] = count(array_intersect_key($itemIds, $seen));
            }
            $seen += $itemIds;
        }

        return $repeated;
    }

    /** @return array<string, int> */
    private static function itemIds(stdClass $call): array
    {
        /** @var list<string> $ids */
        $ids = $call->item_ids === null ? [] : (array) json_decode($call->item_ids, true);

        return array_count_values($ids);
    }
}
