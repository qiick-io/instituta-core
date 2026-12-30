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

    /** Logarithmic bins with finer steps for short answers and a finite overflow bin. */
    public const array TOKEN_BIN_UPPERS = [
        4, 8, 12, 16, 24, 32, 48, 64, 96, 128, 192, 256, 384, 512, 768, 1024, 1536, 2048,
        3072, 4096, 6144, 8192, 12288, 16384, 24576, 32768, 49152, 65536, 98304, 131072,
        196608, 262144, 393216, 524288, 786432, 1048576,
    ];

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
        $markers = [];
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
                'top_visibility' => $call->response_visibility,
            ];
            $bin = self::tokenBin((int) $call->response_token_estimate);
            $bucket = hash('xxh128', json_encode([$dimensions, $bin], JSON_THROW_ON_ERROR));
            $rows[$bucket] ??= [
                ...$dimensions, 'bucket' => $bucket, 'token_bin_upper' => $bin,
                'release_label' => null, ...BrainUsageTotalsService::NO_RESPONSES,
            ];
            // Count a release once per day and scope without multiplying the bins by deployment.
            if ($call->response_release !== null) {
                $marker = hash('xxh128', json_encode([$dimensions, $call->response_release], JSON_THROW_ON_ERROR));
                $markers[$marker] ??= [
                    ...$dimensions, 'bucket' => $marker, 'token_bin_upper' => null,
                    'release_label' => $call->response_release, ...BrainUsageTotalsService::NO_RESPONSES,
                ];
            }
            $deliveredItems = count(self::itemIds($call));
            $rows[$bucket]['calls']++;
            $rows[$bucket]['session_delivered_items'] += $call->agent_session_id === null ? 0 : $deliveredItems;
            $rows[$bucket]['repeated_items'] += $repeatedItems;
            if ($call->response_omitted_count !== null) {
                $rows[$bucket]['omitted_items'] += (int) $call->response_omitted_count;
                $rows[$bucket]['omission_candidates'] += $deliveredItems + (int) $call->response_omitted_count;
            }
        }
        $this->totals->addResponses([...array_values($rows), ...array_values($markers)]);

        return $callIdsByRepeatCount;
    }

    private static function tokenBin(int $estimate): int
    {
        foreach (self::TOKEN_BIN_UPPERS as $upper) {
            if ($estimate <= $upper) {
                return $upper;
            }
        }

        return self::TOKEN_BIN_UPPERS[array_key_last(self::TOKEN_BIN_UPPERS)];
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
