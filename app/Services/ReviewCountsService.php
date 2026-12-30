<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Proposal;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What waits for a person in the session scope (#255): open proposals of the scope and its
 * products, and open gap reports for owners. Drives the Review tabs and the sidebar badge.
 *
 * The deferred Inertia share reads the counts together, with the current perimeter on every visit.
 */
final class ReviewCountsService
{
    /** @var array<string, array{open_proposals: int, open_lessons: int, open_gaps: int}> */
    private array $memo = [];

    /**
     * @return array{open_proposals: int, open_lessons: int, open_gaps: int}
     */
    public function counts(?PerimeterData $perimeter): array
    {
        if ($perimeter === null) {
            return ['open_proposals' => 0, 'open_lessons' => 0, 'open_gaps' => 0];
        }

        $key = implode(':', [
            $perimeter->principalId,
            $perimeter->scopeType->value,
            $perimeter->scopeId,
            $perimeter->role->value,
        ]);

        return $this->memo[$key] ??= $this->aggregate($perimeter);
    }

    /** @return array{open_proposals: int, open_lessons: int, open_gaps: int} */
    private function aggregate(PerimeterData $perimeter): array
    {
        $visible = Proposal::query()->visibleIn($perimeter);
        // Keep the authorization proof outside the nested aggregate for SQLite's parser stack.
        $visibleBatchMembers = (clone $visible)->whereNotNull('proposals.batch_id')->select('proposals.id')->toBase();
        $batchSql = $visibleBatchMembers->toSql();
        $batchBindings = $visibleBatchMembers->getBindings();
        $hiddenBatchMembers = $this->hiddenBatchMembers();
        $own = $visible->reviewEntries()->open()->whereNotExists($hiddenBatchMembers)->toBase()
            ->selectRaw('count(*) as total, count(case when lower(path) like ? then 1 end) as lessons', [AgentLessonService::PATH_PREFIX.'%']);
        $counts = DB::query()->fromSub($own, 'own')->select('own.*');

        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            $products = Proposal::query()->belowForReview($perimeter);
            // The query builder wraps each side of a union in an extra SELECT on SQLite.
            $productBatchMembers = (clone $products)->whereNotNull('proposals.batch_id')->select('proposals.id')->toBase();
            $batchSql .= ' UNION ALL '.$productBatchMembers->toSql();
            $batchBindings = [...$batchBindings, ...$productBatchMembers->getBindings()];
            $productCounts = $products->reviewEntries()->open()->whereNotExists($hiddenBatchMembers)->toBase()
                ->selectRaw('count(*) as total, count(case when lower(path) like ? then 1 end) as lessons', [AgentLessonService::PATH_PREFIX.'%']);
            $counts->crossJoinSub($productCounts, 'products')->addSelect('products.total as product_total', 'products.lessons as product_lessons');
        }
        if ($perimeter->role === RoleEnum::Owner) {
            $counts->selectSub(app(GapReportQueryService::class)->openCountQuery($perimeter), 'gaps');
        }

        $row = DB::selectOne(
            "WITH visible_batch_members AS ({$batchSql}) {$counts->toSql()}",
            [...$batchBindings, ...$counts->getBindings()],
            useReadPdo: false,
        );

        return [
            'open_proposals' => (int) ($row->total ?? 0) + (int) ($row->product_total ?? 0),
            'open_lessons' => (int) ($row->lessons ?? 0) + (int) ($row->product_lessons ?? 0),
            'open_gaps' => (int) ($row->gaps ?? 0),
        ];
    }

    /** A batch counts as one review entry only when every document can be read, just as on the list. */
    private function hiddenBatchMembers(): QueryBuilder
    {
        return DB::table('proposals as batch_members')->selectRaw('1')
            ->whereColumn('batch_members.batch_id', 'proposals.batch_id')
            ->whereColumn('batch_members.organisation_id', 'proposals.organisation_id')
            ->where(static fn (QueryBuilder $source): QueryBuilder => $source
                ->whereColumn('batch_members.source_id', 'proposals.source_id')
                ->orWhere(static fn (QueryBuilder $missingSource): QueryBuilder => $missingSource
                    ->whereNull('batch_members.source_id')->whereNull('proposals.source_id')))
            ->whereNotIn('batch_members.id', DB::table('visible_batch_members')->select('id'));
    }
}
