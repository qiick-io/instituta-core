<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Product;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How much the brain is used, from the daily totals only and inside the caller's perimeter. It returns
 * recorded numbers without a person, a client type or an interpretation. A missing number is never a zero.
 */
final readonly class BrainUsageService
{
    public const array PERIODS = [7, 14, 30, 90];

    public const int DEFAULT_PERIOD_DAYS = 14;

    /** A rate over fewer tasks says little, so only its counts are returned. */
    private const int MINIMUM_TASKS = 20;

    private const array NO_TOTALS = ['context' => 0, 'search' => 0, 'read' => 0, 'tasks' => 0, 'governing' => 0, 'empty' => 0, 'measured' => 0];

    private const array COUNTS = [
        'context_calls' => ['context', 'calls', 'Context packs requested at the start of a task or during it.'],
        'search_calls' => ['search', 'calls', 'Searches.'],
        'read_calls' => ['read', 'calls', 'Items or sections opened.'],
        'tasks' => ['tasks', 'tasks', 'Context sessions. A client that does not reuse its session starts one task per context call.'],
    ];

    private const array RATES = [
        'governing_context_share' => ['governing', 'Context calls that returned at least one rule or governing section. It does not say that the rule was the right one.'],
        'empty_context_share' => ['empty', 'Context calls that returned nothing.'],
    ];

    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /** @return array{period: array{from: string, to: string, days: int}, previous_period: array{from: string, to: string, days: int}, measured_since: string|null, metrics: list<array<string, mixed>>} */
    public function usage(PerimeterData $perimeter, int $days, ?string $productId): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $from = $today->subDays($days - 1);
        $previousFrom = $from->subDays($days);
        $calls = $this->visibleCalls($perimeter, $productId);
        $measuredSince = $calls?->clone()->min('day');
        $measuredSince = is_string($measuredSince) ? substr($measuredSince, 0, 10) : null;
        $current = $calls === null || $measuredSince === null ? null : $this->totals($calls, $from, $today);
        $previous = $calls === null || $measuredSince === null || $previousFrom->toDateString() < $measuredSince
            ? null : $this->totals($calls, $previousFrom, $from->subDay());

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $today->toDateString(), 'days' => $days],
            'previous_period' => ['from' => $previousFrom->toDateString(), 'to' => $from->subDay()->toDateString(), 'days' => $days],
            'measured_since' => $measuredSince,
            'metrics' => $this->metrics($current, $previous, $calls === null ? 'not_available' : 'not_measured'),
        ];
    }

    /**
     * The visibility levels whose calls the caller may count. Empty when a limit on areas or folders hides call totals.
     *
     * @return list<VisibilityEnum>
     */
    public function visibleLevels(PerimeterData $perimeter): array
    {
        // Asked of the live grants, because the perimeter's own maximum is only the credential's ceiling.
        return $perimeter->isLimited() ? [] : array_values(array_filter(VisibilityEnum::cases(), fn (VisibilityEnum $level): bool => $this->perimeters
            ->allowsLocation($perimeter, BrainResourceRegistryService::READ, null, '', $level)));
    }

    /**
     * The daily rows the caller may count, or null when a call could mix what they can and cannot see:
     * a limit on areas or folders does not apply to a whole call.
     */
    public function visibleCalls(PerimeterData $perimeter, ?string $productId, bool $isResponseHistory = false): ?Builder
    {
        [$organisationId, $companyId, $scopeProductId] = $this->scopeColumns->columnsFor($perimeter);
        $levels = $this->visibleLevels($perimeter);

        if ($organisationId === null || $levels === []) {
            return null;
        }

        $calls = DB::table($isResponseHistory ? 'brain_response_days' : 'brain_call_days')->where('organisation_id', $organisationId);
        if ($isResponseHistory) {
            $calls->whereIn('top_visibility', array_column($levels, 'value'));
        } elseif (! in_array(VisibilityEnum::Restricted, $levels, true)) {
            $calls->where(
                static fn (Builder $proven): Builder => $proven->whereIn('top_visibility', array_column($levels, 'value'))
                    // Without a level, only a measured call that returned nothing is safe to count. Calls from
                    // before the history have no client type, and what they returned is unknown.
                    ->orWhere(static fn (Builder $empty): Builder => $empty->whereNull('top_visibility')->whereNotNull('client_type')
                        ->where('governing_calls', 0)->where('evidence_calls', 0)),
            );
        }

        if ($productId !== null || $scopeProductId !== null) {
            return $calls->where('product_id', $productId ?? $scopeProductId);
        }

        // Named records keep MySQL from proving access to every record of the brain.
        $inOrganisation = Product::query()->whereIn('company_id', Company::query()->select('id')->where('organisation_id', $organisationId))->pluck('id')->all();
        $products = $this->perimeters->restrict(Product::query(), $perimeter, recordIds: array_values($inOrganisation))->pluck('id')->all();
        $calls->where(static fn (Builder $scope): Builder => $scope->whereNull('product_id')->orWhereIn('product_id', $products));

        if ($companyId !== null) {
            return $calls->where('company_id', $companyId);
        }

        $inOrganisation = Company::query()->where('organisation_id', $organisationId)->pluck('id')->all();
        $companies = $this->perimeters->restrict(Company::query(), $perimeter, recordIds: array_values($inOrganisation))->pluck('id')->all();

        return $calls->where(static fn (Builder $scope): Builder => $scope->whereNull('company_id')->orWhereIn('company_id', $companies));
    }

    /** @return array<string, int> */
    private function totals(Builder $calls, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = self::NO_TOTALS;
        $rows = $calls->clone()->whereBetween('day', [$from->toDateString(), $to->toDateString()])->groupBy('operation')
            ->selectRaw('operation, sum(calls) as calls, sum(tasks) as tasks, sum(governing_calls) as governing_calls, sum(evidence_calls) as evidence_calls, sum(empty_calls) as empty_calls')
            ->get();

        foreach ($rows as $row) {
            $totals[$row->operation] = (int) $row->calls;
            $totals['tasks'] += (int) $row->tasks;
            $totals['governing'] += (int) $row->governing_calls;
            $totals['empty'] += (int) $row->empty_calls;
            // Calls from before the history have no result, so they are not part of a rate.
            $totals['measured'] += (int) $row->governing_calls + (int) $row->evidence_calls + (int) $row->empty_calls;
        }

        return $totals;
    }

    /**
     * @param  array<string, int>|null  $current
     * @param  array<string, int>|null  $previous
     * @param  'not_available'|'not_measured'  $missing
     * @return list<array<string, mixed>>
     */
    private function metrics(?array $current, ?array $previous, string $missing): array
    {
        $metrics = [];

        foreach (self::COUNTS as $key => [$total, $unit, $definition]) {
            $metrics[] = [
                'key' => $key, 'value' => $current[$total] ?? null, 'previous' => $previous[$total] ?? null, 'unit' => $unit,
                'numerator' => null, 'denominator' => null, 'status' => $current === null ? $missing : 'ok', 'definition' => $definition,
            ];
        }

        foreach (self::RATES as $key => [$total, $definition]) {
            $value = self::share($current, $total);
            $metrics[] = [
                'key' => $key, 'value' => $value, 'previous' => self::share($previous, $total), 'unit' => 'percent',
                'numerator' => $current[$total] ?? null, 'denominator' => $current['measured'] ?? null,
                'status' => match (true) {
                    $current === null => $missing,
                    $value === null => 'insufficient_data',
                    default => 'ok',
                },
                'definition' => $definition,
            ];
        }

        return $metrics;
    }

    /** @param  array<string, int>|null  $totals */
    private static function share(?array $totals, string $total): ?float
    {
        return $totals === null || $totals['tasks'] < self::MINIMUM_TASKS || $totals['measured'] === 0
            ? null : round(100 * $totals[$total] / $totals['measured'], 1);
    }
}
