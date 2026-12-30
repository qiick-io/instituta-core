<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\StatsPeriodData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Aggregates deployment markers and weighted per-tool percentiles inside the reader's perimeter. */
final readonly class BrainResponseMetricsService
{
    private const int COMPARISON_DAYS = 7;

    private const array OWNER_TOOLS = [
        'instituta_admin' => ApiKeyScopeEnum::AdminRead,
        'instituta_gaps' => ApiKeyScopeEnum::BrainReviewRead,
        'instituta_import' => ApiKeyScopeEnum::BrainReviewRead,
        'instituta_reviews' => ApiKeyScopeEnum::BrainReviewRead,
    ];

    public function __construct(private BrainUsageService $usage) {}

    /**
     * @return array{days: list<array{day: string, tool: string, calls: int, p50_estimated_tokens: int, p95_estimated_tokens: int, repeated_share: ?float, omitted_share: ?float}>, release_markers: list<array{day: string, release: string}>}|null
     */
    public function metrics(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId, ?ApiKey $key = null): ?array
    {
        $history = $this->usage->visibleCalls($perimeter, $productId, isResponseHistory: true);
        if ($history === null) {
            return null;
        }

        foreach (self::OWNER_TOOLS as $tool => $scope) {
            if ($perimeter->role !== RoleEnum::Owner || ($key !== null && ! $key->hasScope($scope))) {
                $history->where('tool', '<>', $tool);
            }
        }

        $from = CarbonImmutable::parse($period->from, 'UTC')->subDays(self::COMPARISON_DAYS)->toDateString();
        $history->whereBetween('day', [$from, $period->to]);
        $bins = $history->clone()->whereNotNull('token_bin_upper')
            ->selectRaw('day, tool, token_bin_upper, sum(calls) as calls, sum(omission_candidates) as omission_candidates,
                sum(session_delivered_items) as session_delivered_items, sum(repeated_items) as repeated_items, sum(omitted_items) as omitted_items')
            ->groupBy('day', 'tool', 'token_bin_upper');
        // The first bin whose cumulative count reaches the rank gives the percentile's upper estimate.
        $ranked = DB::query()->fromSub($bins, 'bins')
            ->selectRaw('bins.*, sum(calls) over (partition by day, tool) as total_calls,
                sum(calls) over (partition by day, tool order by token_bin_upper rows unbounded preceding) as cumulative_calls');
        $days = DB::query()->fromSub($ranked, 'ranked_bins')
            ->selectRaw('day, tool, max(total_calls) as calls,
                min(case when cumulative_calls * 100 >= total_calls * 50 then token_bin_upper end) as p50,
                min(case when cumulative_calls * 100 >= total_calls * 95 then token_bin_upper end) as p95,
                sum(repeated_items) as repeated_items, sum(session_delivered_items) as session_delivered_items,
                sum(omitted_items) as omitted_items, sum(omission_candidates) as omission_candidates')
            ->groupBy('day', 'tool')->orderBy('day')->orderBy('tool')->get()
            ->map(static fn (stdClass $row): array => [
                'day' => (string) $row->day,
                'tool' => (string) $row->tool,
                'calls' => (int) $row->calls,
                'p50_estimated_tokens' => (int) $row->p50,
                'p95_estimated_tokens' => (int) $row->p95,
                'repeated_share' => self::share((int) $row->repeated_items, (int) $row->session_delivered_items),
                'omitted_share' => self::share((int) $row->omitted_items, (int) $row->omission_candidates),
            ])->all();

        $markers = $history->whereNotNull('release_label')
            ->selectRaw('min(day) as first_day, release_label')
            ->groupBy('release_label')->orderBy('first_day')->orderBy('release_label')->get()
            ->map(static fn (stdClass $row): array => ['day' => (string) $row->first_day, 'release' => (string) $row->release_label])->all();

        return ['days' => array_values($days), 'release_markers' => array_values($markers)];
    }

    private static function share(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(100 * $numerator / $denominator, 1);
    }
}
