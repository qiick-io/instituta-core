<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Gap reports of the perimeter's own scope (#229), for the owners' Gaps page, within its area
 * and path limits (#334).
 */
final class GapReportQueryService
{
    private const int ID_READ_CHUNK = 500;

    private const int MYSQL_READ_TIMEOUT_MILLISECONDS = 3000;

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
        return (int) $this->openCountQuery($perimeter)->value('aggregate');
    }

    /** Exposes the same count for the review tabs' single aggregate statement. */
    public function openCountQuery(PerimeterData $perimeter): QueryBuilder
    {
        return $this->visibilityQuery(
            $perimeter,
            GapReport::query()->where('status', GapReportStatusEnum::Open),
        )->toBase()->selectRaw('count(*) as aggregate');
    }

    /**
     * Counts for an already authorized page of graph items, without hydrating matching reports.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int>
     */
    public function openCountsForGraphItems(PerimeterData $perimeter, array $itemIds): array
    {
        $visibleIds = array_diff($itemIds, app(AgentLessonCaseService::class)->hiddenItemIds($perimeter, $itemIds));
        if ($visibleIds === []) {
            return [];
        }

        $connection = (new Item)->getConnection();
        $items = $connection->table('items as graph_items')->useWritePdo()->whereIn('graph_items.id', $visibleIds);
        $reference = $this->visibleReference(
            Item::query()->whereColumn('items.id', 'graph_items.id'),
            $connection->getDriverName(),
        );
        $count = $this->openCountQuery($perimeter)->whereExists($reference);

        return $items->select('graph_items.id')->selectSub($count, 'open_gaps')->pluck('open_gaps', 'id')
            ->map(static fn (mixed $total): int => (int) $total)->all();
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
        return $this->filterVisibleRelated($perimeter, $this->visibilityQuery($perimeter, $query)->get());
    }

    /**
     * The newest open reports the perimeter may see, for grouping (#753). A product keeps the
     * reports that name one of its items, unless the scope already is that product. Pass the last
     * report of a page as `$before` to continue with older ones.
     *
     * @return Collection<int, GapReport>
     */
    public function newestOpen(PerimeterData $perimeter, int $limit, ?GapReportKindEnum $kind = null, ?string $productId = null, ?GapReport $before = null): Collection
    {
        $query = $this->boundMysqlRead($this->visibilityQuery($perimeter, GapReport::query()->where('status', GapReportStatusEnum::Open)));

        if ($kind !== null) {
            $query->where('kind', $kind);
        }

        if ($before !== null) {
            $createdAt = $before->getRawOriginal('created_at');
            $query->where(static fn (Builder $older) => $older->where('created_at', '<', $createdAt)
                ->orWhere(static fn (Builder $tied) => $tied->where('created_at', $createdAt)->where('id', '<', $before->id)));
        }

        if ($productId !== null && $productId !== $perimeter->scopeId) {
            $this->whereNamesProduct($query, $perimeter, $productId);
        }

        return $this->filterVisibleRelated($perimeter, $query->latest()->orderByDesc('id')->limit($limit)->get());
    }

    /**
     * Kinds and dates of the reports still open, and of those created, decided or fixed since a
     * moment, for the owners' statistics. Never their text or reporter.
     *
     * @return SupportCollection<int, \stdClass>
     */
    public function datesSince(PerimeterData $perimeter, CarbonImmutable $since, ?string $productId = null): SupportCollection
    {
        $query = $this->visibilityQuery($perimeter, GapReport::query()->where(static fn (Builder $relevant) => $relevant
            ->where('status', GapReportStatusEnum::Open)->orWhere('created_at', '>=', $since)->orWhere('decided_at', '>=', $since)
            // A fix can go live long after its gap became a proposal.
            ->orWhereIn('proposal_id', Proposal::query()->select('id')->where('merged_at', '>=', $since)->orWhere('decided_at', '>=', $since))));

        if ($productId !== null && $productId !== $perimeter->scopeId) {
            $this->whereNamesProduct($query, $perimeter, $productId);
        }

        return $query->toBase()->get(['kind', 'status', 'created_at', 'decided_at', 'proposal_id']);
    }

    /** @param Builder<GapReport> $query */
    private function whereNamesProduct(Builder $query, PerimeterData $perimeter, string $productId): void
    {
        $query->whereExists($this->visibleReference(
            $this->referencableItems($perimeter)->where('items.product_id', $productId),
            $query->getModel()->getConnection()->getDriverName(),
        ));
    }

    /**
     * @param  list<string>  $gapReportIds
     * @return Collection<int, GapReport>
     */
    public function findManyInPerimeter(PerimeterData $perimeter, array $gapReportIds): Collection
    {
        $reports = new Collection;
        foreach (array_chunk($gapReportIds, self::ID_READ_CHUNK) as $ids) {
            foreach ($this->filterVisibleRelated($perimeter, $this->boundMysqlRead(
                $this->visibilityQuery($perimeter, GapReport::query()->whereKey($ids)),
            )->get()) as $report) {
                $reports->push($report);
            }
        }

        return $reports;
    }

    /**
     * Both semijoin and standalone materialization can expand the organisation's gap candidates
     * before LIMIT. Keep the grant proofs correlated with the indexed lookups.
     *
     * @param  Builder<GapReport>  $query
     * @return Builder<GapReport>
     */
    private function boundMysqlRead(Builder $query): Builder
    {
        return $query->getModel()->getConnection()->getDriverName() === 'mysql'
            ? $query->selectRaw("/*+ SET_VAR(optimizer_switch = 'semijoin=off,materialization=off') MAX_EXECUTION_TIME(".self::MYSQL_READ_TIMEOUT_MILLISECONDS.') */ gap_reports.*')
            : $query;
    }

    /** @param Collection<int, GapReport> $gapReports
     * @return Collection<int, GapReport>
     */
    private function filterVisibleRelated(PerimeterData $perimeter, Collection $gapReports): Collection
    {
        $relatedItemIds = $gapReports->flatMap(static fn (GapReport $gapReport): array => array_column($gapReport->related ?? [], 'item'))->unique()->values()->all();
        if ($relatedItemIds === []) {
            return $gapReports;
        }

        $visibleItemIds = array_flip(Item::query()->withinPerimeter($perimeter)->whereKey($relatedItemIds)->pluck('id')->all());

        $visibleItemIds = array_diff_key($visibleItemIds, array_flip(app(AgentLessonCaseService::class)->hiddenItemIds($perimeter, array_keys($visibleItemIds))));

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
        $allowedItems = $this->referencableItems($perimeter);
        $driver = $query->getModel()->getConnection()->getDriverName();

        $visibleReference = $this->visibleReference($allowedItems, $driver);

        return $query->useWritePdo()
            ->where('scope_type', $perimeter->scopeType)
            ->where('scope_id', $perimeter->scopeId)
            ->where(function (Builder $reports) use ($allowedReports, $visibleReference): void {
                $reports
                    ->where(function (Builder $authorizedEmpty) use ($allowedReports): void {
                        $authorizedEmpty
                            ->where(function (Builder $emptyRelated): void {
                                $emptyRelated
                                    ->whereNull('gap_reports.related')
                                    ->orWhereJsonLength('gap_reports.related', 0);
                            })
                            ->whereIn('gap_reports.id', $allowedReports);
                    })
                    ->orWhereExists($visibleReference);
            });
    }

    /**
     * Items whose visibility alone shows a report. A lesson's shell never does: its text and
     * evidence have narrower readers, and a report always names another entry beside it.
     *
     * @return Builder<Item>
     */
    private function referencableItems(PerimeterData $perimeter): Builder
    {
        return Item::query()->withinPerimeter($perimeter)->select('id')
            ->where(fn (Builder $items) => $items->where('items.path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                ->orWhereNotIn('items.source_id', Source::query()->where('provider', SourceProviderEnum::Native->value)->select('id')));
    }

    /** @param Builder<Item> $items */
    private function visibleReference(Builder $items, string $driver): QueryBuilder
    {
        return match ($driver) {
            'mysql' => $this->mysqlVisibleReference($items),
            'pgsql' => $items->whereRaw("CAST(gap_reports.related AS jsonb) @> jsonb_build_array(jsonb_build_object('item', items.id))")->toBase(),
            'mariadb' => $items->whereRaw("JSON_CONTAINS(gap_reports.related, JSON_OBJECT('item', items.id))")->toBase(),
            default => $items->whereRaw("EXISTS (SELECT 1 FROM json_each(gap_reports.related) reference WHERE json_extract(reference.value, '$.item') = items.id)")->toBase(),
        };
    }

    /**
     * Drive the lookup from the report's small reference list. The JSON comparison preserves
     * exact identifier matching even if the primary key uses a case-insensitive collation.
     *
     * @param  Builder<Item>  $allowedItems
     */
    private function mysqlVisibleReference(Builder $allowedItems): QueryBuilder
    {
        $allowedItems->whereColumn('items.id', 'gap_reference.item_id')
            ->whereRaw("JSON_CONTAINS(gap_reports.related, JSON_OBJECT('item', items.id))");

        return $allowedItems->getModel()->getConnection()->query()
            ->fromRaw("JSON_TABLE(JSON_EXTRACT(gap_reports.related, '$**.item'), '$[*]' COLUMNS (item_id VARCHAR(36) PATH '$')) AS gap_reference")
            ->selectRaw('1')
            ->whereExists($allowedItems->toBase());
    }

    /**
     * @return Paginator<int, array{id: string, kind: string, status: string, summary: string, question: string|null, related: list<array{item: string, stable_key: string, path: string, title: string, anchor: string|null}>, reporter: string|null, proposal_id: string|null, is_linked: bool, created_at: string|null}>
     */
    public function listForUi(PerimeterData $perimeter, GapReportStatusEnum $status, string $search = ''): Paginator
    {
        $page = $this->uiQuery($perimeter, $status, $search)->latest()->orderByDesc('id')->simplePaginate(25)->withQueryString();
        $this->filterVisibleRelated($perimeter, new Collection($page->items()));

        return $page->through($this->uiRow(...));
    }

    /** @return list<array<string, mixed>> */
    public function rowsBesideForUi(PerimeterData $perimeter, GapReportStatusEnum $status, string $search, ?Cursor $cursor, bool $isForward, int $limit): array
    {
        $query = $this->uiQuery($perimeter, $status, $search);
        if ($cursor !== null) {
            $createdAt = Carbon::parse((string) $cursor->parameter('created_at'))->setTimezone(config()->string('app.timezone'));
            $beyond = $isForward ? '<' : '>';
            $query->where('created_at', $beyond.'=', $createdAt)->where(static fn (Builder $position): Builder => $position
                ->where('created_at', $beyond, $createdAt)->orWhere('id', $beyond, $cursor->parameter('id')));
        }

        $direction = $isForward ? 'desc' : 'asc';
        $reports = $query->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($limit)->get();

        return array_values($this->filterVisibleRelated($perimeter, $reports)->map($this->uiRow(...))->all());
    }

    /** @return Builder<GapReport> */
    private function uiQuery(PerimeterData $perimeter, GapReportStatusEnum $status, string $search): Builder
    {
        $query = $this->boundMysqlRead($this->visibilityQuery($perimeter, GapReport::query()->with('reporter')->where('status', $status)))
            ->withExists('resolutionSource');

        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $related = $this->visibleReference(
                $this->referencableItems($perimeter)->whereLike('items.path', $pattern),
                $query->getModel()->getConnection()->getDriverName(),
            );
            $query->where(fn (Builder $matches) => $matches->whereLike('summary', $pattern)
                ->orWhereLike('question', $pattern)->orWhereExists($related));
        }

        return $query;
    }

    /** @return array{id: string, kind: string, status: string, summary: string, question: string|null, related: list<array{item: string, stable_key: string, path: string, title: string, anchor: string|null}>, reporter: string|null, proposal_id: string|null, is_linked: bool, created_at: string|null} */
    private function uiRow(GapReport $gapReport): array
    {
        return [
            'id' => $gapReport->id,
            'kind' => $gapReport->kind->value,
            'status' => $gapReport->status->value,
            'summary' => $gapReport->summary,
            'question' => $gapReport->question,
            'related' => $gapReport->related ?? [],
            'reporter' => $gapReport->reporter?->name,
            'proposal_id' => $gapReport->proposal_id,
            'is_linked' => $gapReport->status === GapReportStatusEnum::Open && $gapReport->resolution_source_exists,
            'created_at' => $gapReport->created_at?->toIso8601String(),
        ];
    }
}
