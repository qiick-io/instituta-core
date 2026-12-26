<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Models\Item;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Ranks readable items using daily counts, without reading individual call records. */
final readonly class BrainItemUsageService
{
    private const int LIST_LIMIT = 20;

    public function __construct(private PerimeterScopeColumnsService $scopeColumns) {}

    /** @return array<string, mixed> */
    public function items(PerimeterData $perimeter, int $days, ?string $productId): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $from = $today->subDays($days - 1);
        [$organisationId, , $scopeProductId] = $this->scopeColumns->columnsFor($perimeter);
        $productId ??= $scopeProductId;
        $items = Item::query()->withinPerimeter($perimeter)->where('items.organisation_id', $organisationId)
            // Exact lesson reads also depend on current task records and the approved revision.
            ->whereNotLike('items.path', AgentLessonService::PATH_PREFIX.'%')
            ->when($productId !== null, static fn ($query) => $query->where('items.product_id', $productId))->toBase();
        $history = DB::table('brain_item_days')->where('organisation_id', $organisationId);
        $firstRecorded = $history->clone()->whereIn('item_id', $items->clone()->select('items.id'))
            ->selectRaw('min(case when read_hits > 0 then day end) as read_day, min(case when omitted_hits > 0 then day end) as omission_day')->first();
        $counts = $history->clone()->whereBetween('day', [$from->toDateString(), $today->toDateString()]);
        $totals = $counts->clone()->selectRaw('item_id, sum(read_hits) as read_count, sum(omitted_hits) as omission_count')->groupBy('item_id');
        $ranked = $items->clone()->joinSub($totals, 'item_usage', 'item_usage.item_id', '=', 'items.id');
        $measuredSince = $firstRecorded?->read_day;
        $hasFullHistory = is_string($measuredSince) && $measuredSince <= $from->toDateString();
        $neverRead = $hasFullHistory
            ? $items->clone()->where('items.status', ItemStatusEnum::Active->value)->where('items.created_at', '<=', $from)
                ->whereNotExists($history->clone()->whereColumn('brain_item_days.item_id', 'items.id')->where('read_hits', '>', 0))
                ->orderBy('items.title')->orderBy('items.id')->limit(self::LIST_LIMIT)->get(['items.id', 'items.title'])->all()
            : null;

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $today->toDateString(), 'days' => $days],
            'measured_since' => $measuredSince,
            'first_omission_on' => $firstRecorded?->omission_day,
            'most_read' => $this->top($ranked, 'read_count'),
            'never_read' => $neverRead,
            'most_omitted' => $this->top($ranked, 'omission_count'),
        ];
    }

    /**
     * @param  'read_count'|'omission_count'  $counter
     * @return list<array{id: string, title: string, count: int}>
     */
    private function top(Builder $ranked, string $counter): array
    {
        return array_values($ranked->clone()->where('item_usage.'.$counter, '>', 0)->orderByDesc('item_usage.'.$counter)
            ->orderBy('items.id')->limit(self::LIST_LIMIT)->get(['items.id', 'items.title', 'item_usage.'.$counter])
            ->map(static fn (object $item): array => ['id' => $item->id, 'title' => $item->title, 'count' => (int) $item->{$counter}])->all());
    }
}
