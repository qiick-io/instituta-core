<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\StatsPeriodData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use Illuminate\Support\Collection;
use stdClass;

/** Aggregates deployment markers and weighted per-tool percentiles inside the reader's perimeter. */
final readonly class BrainResponseMetricsService
{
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

        $rows = $history->whereBetween('day', [$period->previousFrom, $period->to])
            ->selectRaw('day, tool, release_label, token_estimate, sum(calls) as calls, sum(omission_candidates) as omission_candidates,
                sum(session_delivered_items) as session_delivered_items, sum(repeated_items) as repeated_items, sum(omitted_items) as omitted_items')
            ->groupBy('day', 'tool', 'release_label', 'token_estimate')->orderBy('day')->orderBy('tool')->orderBy('token_estimate')->get();
        $days = [];
        foreach ($rows->groupBy('day') as $day => $dailyRows) {
            foreach ($dailyRows->groupBy('tool') as $tool => $toolRows) {
                $days[] = ['day' => (string) $day, 'tool' => (string) $tool, ...$this->summarise($toolRows)];
            }
        }

        return ['days' => $days, 'release_markers' => $this->releaseMarkers($rows)];
    }

    /**
     * @param  Collection<int, stdClass>  $rows  Estimates in ascending order.
     * @return array{calls: int, p50_estimated_tokens: int, p95_estimated_tokens: int, repeated_share: ?float, omitted_share: ?float}
     */
    private function summarise(Collection $rows): array
    {
        $calls = (int) $rows->sum('calls');
        $medianRank = (int) ceil($calls * 0.50);
        $tailRank = (int) ceil($calls * 0.95);
        $rank = 0;
        $median = null;
        $tail = 0;
        foreach ($rows as $row) {
            $rank += (int) $row->calls;
            if ($rank >= $medianRank) {
                $median ??= (int) $row->token_estimate;
            }
            if ($rank >= $tailRank) {
                $tail = (int) $row->token_estimate;
                break;
            }
        }
        $sessionDelivered = (int) $rows->sum('session_delivered_items');
        $omitted = (int) $rows->sum('omitted_items');
        $candidates = (int) $rows->sum('omission_candidates');

        return [
            'calls' => $calls,
            'p50_estimated_tokens' => $median ?? 0,
            'p95_estimated_tokens' => $tail,
            'repeated_share' => $sessionDelivered === 0 ? null : round(100 * $rows->sum('repeated_items') / $sessionDelivered, 1),
            'omitted_share' => $candidates === 0 ? null : round(100 * $omitted / $candidates, 1),
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<array{day: string, release: string}>
     */
    private function releaseMarkers(Collection $rows): array
    {
        $previousReleases = [];
        $markers = [];
        foreach ($rows->whereNotNull('release_label')->groupBy('day') as $day => $dailyRows) {
            $releases = $dailyRows->pluck('release_label')->unique()->sort()->all();
            foreach (array_diff($releases, $previousReleases) as $release) {
                $markers[] = ['day' => (string) $day, 'release' => $release];
            }
            $previousReleases = $releases;
        }

        return $markers;
    }
}
