<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\GapReportStatusEnum;
use App\Models\GapReport;
use App\Models\Item;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Gap reports of the perimeter's own scope (#229), for the owners' Gaps page, within its area
 * and path limits (#334).
 */
final class GapReportQueryService
{
    public function findInPerimeter(PerimeterData $perimeter, string $gapReportId): ?GapReport
    {
        return $this->visibleIn($perimeter, GapReport::query()->whereKey($gapReportId))->first();
    }

    /**
     * Open gap reports the perimeter may see, for the review badge.
     *
     * SQL COUNT of the same visibility predicate as {@see visibleIn()} (authorized empty-related
     * reports, or reports naming at least one perimeter item) — never loads every open gap into PHP.
     */
    public function openCount(PerimeterData $perimeter): int
    {
        return $this->visibilityQuery(
            $perimeter,
            GapReport::query()->where('status', GapReportStatusEnum::Open),
        )->count();
    }

    /**
     * The scope's gap reports from a query, within the area and path limits (#334): under a limit,
     * a report naming items shows only when one of them is inside, and lists only those; a report
     * naming no item is about missing knowledge and shows.
     *
     * @param  Builder<GapReport>  $query
     * @return Collection<int, GapReport>
     */
    public function visibleIn(PerimeterData $perimeter, Builder $query): Collection
    {
        $gapReports = $this->visibilityQuery($perimeter, $query)->get();

        $relatedItemIds = $gapReports->flatMap(static fn (GapReport $gapReport): array => array_column($gapReport->related ?? [], 'item'))->unique()->values()->all();
        $visibleItemIds = array_flip(Item::query()->withinPerimeter($perimeter)->whereKey($relatedItemIds)->pluck('id')->all());

        $visibleRelated = static fn (GapReport $gapReport): array => array_values(array_filter(
            $gapReport->related ?? [],
            static fn (array $related): bool => isset($visibleItemIds[$related['item']]),
        ));

        return $gapReports
            ->each(static function (GapReport $gapReport) use ($visibleRelated): void {
                if (($gapReport->related ?? []) !== []) {
                    $gapReport->related = $visibleRelated($gapReport);
                }
            })
            ->values();
    }

    /**
     * Badge and list share one predicate: an authorized report with no related items, or any
     * report that names at least one item inside the perimeter (area and path limits included).
     *
     * @param  Builder<GapReport>  $query
     * @return Builder<GapReport>
     */
    private function visibilityQuery(PerimeterData $perimeter, Builder $query): Builder
    {
        $allowedReports = app(BrainPerimeterQueryService::class)->restrict(GapReport::query(), $perimeter)->select('id');
        $allowedItems = Item::query()->withinPerimeter($perimeter)->select('id');
        $driver = $query->getModel()->getConnection()->getDriverName();

        match ($driver) {
            'pgsql' => $allowedItems->whereRaw("CAST(gap_reports.related AS jsonb) @> jsonb_build_array(jsonb_build_object('item', items.id))"),
            'mysql', 'mariadb' => $allowedItems->whereRaw("JSON_CONTAINS(gap_reports.related, JSON_OBJECT('item', items.id))"),
            default => $allowedItems->whereRaw("EXISTS (SELECT 1 FROM json_each(gap_reports.related) reference WHERE json_extract(reference.value, '$.item') = items.id)"),
        };

        return $query
            ->where('scope_type', $perimeter->scopeType)
            ->where('scope_id', $perimeter->scopeId)
            ->where(function (Builder $reports) use ($allowedReports, $allowedItems): void {
                $reports
                    ->where(function (Builder $authorizedEmpty) use ($allowedReports): void {
                        $authorizedEmpty
                            ->whereIn('gap_reports.id', $allowedReports)
                            ->where(function (Builder $emptyRelated): void {
                                $emptyRelated
                                    ->whereNull('gap_reports.related')
                                    ->orWhereJsonLength('gap_reports.related', 0);
                            });
                    })
                    ->orWhereExists($allowedItems->toBase());
            });
    }

    /**
     * @return list<array{id: string, kind: string, status: string, summary: string, question: string|null, related: list<array<string, mixed>>, reporter: string|null, proposal_id: string|null, created_at: string|null}>
     */
    public function listForUi(PerimeterData $perimeter, GapReportStatusEnum $status): array
    {
        return array_values($this->visibleIn($perimeter, GapReport::query()
            ->with('reporter')
            ->where('status', $status)
            ->latest())
            ->map(static fn (GapReport $gapReport): array => [
                'id' => $gapReport->id,
                'kind' => $gapReport->kind->value,
                'status' => $gapReport->status->value,
                'summary' => $gapReport->summary,
                'question' => $gapReport->question,
                'related' => $gapReport->related ?? [],
                'reporter' => $gapReport->reporter?->name,
                'proposal_id' => $gapReport->proposal_id,
                'created_at' => $gapReport->created_at?->toDateTimeString(),
            ])
            ->all());
    }
}
