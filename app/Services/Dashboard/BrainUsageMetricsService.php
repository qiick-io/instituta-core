<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\StatsPeriodData;
use App\Enums\ClientTypeDisplayEnum;
use App\Models\Company;
use App\Models\Product;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How much the brain is used and what context calls return, from the daily totals only. A call can
 * mix areas, so a viewer with area or path limits gets no call numbers.
 */
final readonly class BrainUsageMetricsService
{
    /** A rate over fewer tasks, or decisions, shows chance as a trend. */
    public const int MINIMUM_SAMPLE = 20;

    /** The chart takes five series: four products and the others. */
    private const int NAMED_SERIES = 4;

    private const int MAXIMUM_SERIES = 5;

    private const string NO_PRODUCT = 'none';

    private const string OTHER_PRODUCTS = 'other';

    private const array OPERATIONS = ['context', 'search', 'read'];

    public function __construct(private BrainPerimeterQueryService $perimeters) {}

    public static function rate(int $numerator, int $denominator, int $sample): ?float
    {
        return $sample < self::MINIMUM_SAMPLE || $denominator === 0 ? null : round(100 * $numerator / $denominator, 1);
    }

    /** @return list<array{id: string, name: string}> Products the viewer can filter by. */
    public function products(PerimeterData $perimeter): array
    {
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            return [];
        }

        return array_values($this->perimeters->restrict(Product::query(), $perimeter)->orderBy('name')->get(['id', 'name'])
            ->map(static fn (Product $product): array => ['id' => $product->id, 'name' => $product->name])->all());
    }

    /**
     * @return array{
     *     measured_since: string|null,
     *     context: array{calls: int, previous: int|null, tasks: int},
     *     results: array{governing: int, evidence: int, empty: int, share: float|null, previous_share: float|null},
     *     series: list<array{key: string, label: string|null}>,
     *     rows: array<string, list<array<string, int|string>>>,
     *     client_types: list<array{key: string, calls: int}>|null
     * }|null
     */
    public function usage(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId): ?array
    {
        if ($perimeter->isLimited()) {
            return null;
        }

        $products = array_column($this->products($perimeter), 'name', 'id');
        $calls = $this->visibleCalls($perimeter, array_keys($products), $productId);
        $measuredSince = (clone $calls)->orderBy('day')->value('day');
        $days = (clone $calls)->whereBetween('day', [$period->previousFrom, $period->to])
            ->groupBy('day', 'operation', 'product_id')
            ->selectRaw('day, operation, product_id, sum(calls) as calls, sum(tasks) as tasks, sum(governing_calls) as governing_calls, sum(evidence_calls) as evidence_calls, sum(empty_calls) as empty_calls')
            ->get();
        $current = $days->where('day', '>=', $period->from);
        $previous = $days->where('day', '<', $period->from);
        $isComparable = $period->isComparable($measuredSince);
        $sum = static fn (Collection $rows, string $column): int => (int) $rows->where('operation', 'context')->sum($column);

        return [
            'measured_since' => $measuredSince,
            'context' => [
                'calls' => $sum($current, 'calls'),
                'previous' => $isComparable ? $sum($previous, 'calls') : null,
                'tasks' => $sum($current, 'tasks'),
            ],
            'results' => [
                'governing' => $sum($current, 'governing_calls'),
                'evidence' => $sum($current, 'evidence_calls'),
                'empty' => $sum($current, 'empty_calls'),
                'share' => $this->governingShare($current, $sum),
                'previous_share' => $isComparable ? $this->governingShare($previous, $sum) : null,
            ],
            ...$this->chart($current, $period, $measuredSince, $products),
            'client_types' => $this->clientTypes($perimeter, $period, $productId),
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  \Closure(Collection<int, \stdClass>, string): int  $sum
     */
    private function governingShare(Collection $rows, \Closure $sum): ?float
    {
        $measured = $sum($rows, 'governing_calls') + $sum($rows, 'evidence_calls') + $sum($rows, 'empty_calls');

        return self::rate($sum($rows, 'governing_calls'), $measured, $sum($rows, 'tasks'));
    }

    /**
     * Rows of the viewer's scope, their products and at most their visibility.
     *
     * @param  list<string>  $productIds
     */
    private function visibleCalls(PerimeterData $perimeter, array $productIds, ?string $productId): Builder
    {
        $calls = DB::table('brain_call_days')->where($perimeter->scopeType->value.'_id', $perimeter->scopeId);

        if ($productId !== null) {
            $calls->where('product_id', $productId);
        } elseif ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            $calls->where(static fn (Builder $visible) => $visible->whereNull('product_id')->orWhereIn('product_id', $productIds));
        }

        if ($perimeter->scopeType === ScopeTypeEnum::Organisation) {
            $companies = $this->perimeters->restrict(Company::query(), $perimeter)->pluck('id')->all();
            $calls->where(static fn (Builder $visible) => $visible->whereNull('company_id')->orWhereIn('company_id', $companies));
        }

        if ($perimeter->maxVisibility !== VisibilityEnum::Restricted) {
            $levels = [$perimeter->maxVisibility, ...$perimeter->maxVisibility->widerLevels()];
            // Without a visibility the call returned nothing, unless it is older than this history: then nobody knows.
            $calls->where(static fn (Builder $visible) => $visible->whereIn('top_visibility', $levels)
                ->orWhere(static fn (Builder $empty) => $empty->whereNull('top_visibility')->whereNotNull('client_type')));
        }

        return $calls;
    }

    /**
     * One row a day since measuring started: earlier days are missing, never zero.
     *
     * @param  Collection<int, \stdClass>  $current
     * @param  array<string, string>  $products
     * @return array{series: list<array{key: string, label: string|null}>, rows: array<string, list<array<string, int|string>>>}
     */
    private function chart(Collection $current, StatsPeriodData $period, ?string $measuredSince, array $products): array
    {
        $totals = $current->groupBy(static fn (\stdClass $row): string => $row->product_id ?? self::NO_PRODUCT)
            ->map(static fn (Collection $rows): int => (int) $rows->sum('calls'))->sortDesc()->keys();
        $named = $totals->count() > self::MAXIMUM_SERIES ? $totals->take(self::NAMED_SERIES) : $totals;
        $keys = $named->count() < $totals->count() ? [...$named, self::OTHER_PRODUCTS] : $named->all();
        $days = $measuredSince === null ? [] : array_values(array_filter($period->days(), static fn (string $day): bool => $day >= $measuredSince));

        $counts = [];
        foreach ($current as $row) {
            $key = $row->product_id ?? self::NO_PRODUCT;
            $key = $named->contains($key) ? $key : self::OTHER_PRODUCTS;
            $counts[$row->operation][$row->day][$key] = ($counts[$row->operation][$row->day][$key] ?? 0) + (int) $row->calls;
        }

        $rows = [];
        foreach (self::OPERATIONS as $operation) {
            $rows[$operation] = $keys === [] ? [] : array_map(
                static fn (string $day): array => ['date' => $day, ...array_fill_keys($keys, 0), ...($counts[$operation][$day] ?? [])], $days,
            );
        }

        return [
            'series' => array_map(static fn (string $key): array => ['key' => $key, 'label' => $products[$key] ?? null], array_values($keys)),
            'rows' => $rows,
        ];
    }

    /**
     * Calls by client label, only for a viewer who sees every call of the organisation: the
     * three-person minimum was checked on all of them. Null when no breakdown may be shown. One
     * unsafe label hides them all, because the total would reveal it.
     *
     * @return list<array{key: string, calls: int}>|null
     */
    private function clientTypes(PerimeterData $perimeter, StatsPeriodData $period, ?string $productId): ?array
    {
        if ($productId !== null || $perimeter->scopeType !== ScopeTypeEnum::Organisation
            || ! $this->perimeters->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ)) {
            return null;
        }

        // Until the first rollup of a day the decision of the day before is stale.
        $approved = static fn (): Builder => DB::table('brain_client_type_groups as approved')->where('approved.organisation_id', $perimeter->scopeId)->where('approved.day', $period->to);
        // One statement, so an erasure between two reads cannot pair old approvals with new totals.
        $calls = DB::table('brain_call_days as totals')
            ->leftJoinSub($approved(), 'approved', 'approved.client_type', '=', 'totals.client_type')
            ->where('totals.organisation_id', $perimeter->scopeId)->whereBetween('totals.day', [$period->from, $period->to])
            ->whereNotNull('totals.client_type')->groupBy('totals.client_type', 'approved.display')
            ->selectRaw('totals.client_type, approved.display, sum(totals.calls) as calls')
            ->selectSub($approved()->where('approved.display', ClientTypeDisplayEnum::Small->value)->selectRaw('count(*)'), 'small_labels')
            ->get();
        $small = $calls->where('display', ClientTypeDisplayEnum::Small->value);
        // The combination was approved as a whole. With fewer labels in this period it can be one person.
        if ($small->isNotEmpty() && $small->count() !== (int) $small->first()->small_labels) {
            return null;
        }

        $groups = [];
        foreach ($calls as $row) {
            // A label nobody used in the last 30 days was not checked, so it cannot be shown or hidden safely.
            $display = $row->display ?? ClientTypeDisplayEnum::Hidden->value;
            if ($display === ClientTypeDisplayEnum::Hidden->value) {
                return null;
            }
            $key = $display === ClientTypeDisplayEnum::Own->value ? $row->client_type : ClientTypeDisplayEnum::Small->value;
            $groups[$key] = ($groups[$key] ?? 0) + (int) $row->calls;
        }
        arsort($groups);

        return $groups === [] ? null : array_map(static fn (string $key): array => ['key' => $key, 'calls' => $groups[$key]], array_keys($groups));
    }
}
