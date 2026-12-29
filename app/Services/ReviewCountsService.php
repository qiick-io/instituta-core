<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Proposal;
use Illuminate\Support\Facades\DB;

/**
 * What waits for a person in the session scope (#255): open proposals with the lessons of its products, and for owners open gap
 * reports. Drives the Review tabs and the sidebar badge.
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
        $own = Proposal::query()->visibleIn($perimeter)->reviewEntries()->open()->toBase()
            ->selectRaw('count(*) as total, count(case when lower(path) like ? then 1 end) as lessons', [AgentLessonService::PATH_PREFIX.'%']);
        $counts = DB::query()->useWritePdo()->fromSub($own, 'own')->select('own.*');

        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            $counts->selectSub(Proposal::query()->lessonsBelow($perimeter)->reviewEntries()->open()->toBase()->selectRaw('count(*)'), 'product_lessons');
        }
        if ($perimeter->role === RoleEnum::Owner) {
            $counts->selectSub(app(GapReportQueryService::class)->openCountQuery($perimeter), 'gaps');
        }

        $row = $counts->first();
        $productLessons = (int) ($row->product_lessons ?? 0);

        return [
            'open_proposals' => (int) ($row->total ?? 0) + $productLessons,
            'open_lessons' => (int) ($row->lessons ?? 0) + $productLessons,
            'open_gaps' => (int) ($row->gaps ?? 0),
        ];
    }
}
