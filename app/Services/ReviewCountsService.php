<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Proposal;
use App\Services\Authorization\PerimeterShareCacheService;

/**
 * What waits for a person in the session scope (#255): open proposals, and for owners open gap
 * reports. Drives the Review tabs and the sidebar badge.
 *
 * Counts are cached briefly per principal + scope + role; mutations bump the scope generation
 * through {@see PerimeterShareCacheService}.
 */
final class ReviewCountsService
{
    public function __construct(
        private readonly PerimeterShareCacheService $shareCache,
    ) {}

    /**
     * @return array{open_proposals: int, open_gaps: int}
     */
    public function counts(?PerimeterData $perimeter, bool $withoutCache = false): array
    {
        if ($perimeter === null) {
            return ['open_proposals' => 0, 'open_gaps' => 0];
        }

        if ($withoutCache) {
            return $this->compute($perimeter);
        }

        /** @var array{open_proposals: int, open_gaps: int} */
        return $this->shareCache->rememberReviewCounts(
            $perimeter,
            fn (): array => $this->compute($perimeter),
        );
    }

    /**
     * @return array{open_proposals: int, open_gaps: int}
     */
    private function compute(PerimeterData $perimeter): array
    {
        return [
            'open_proposals' => Proposal::query()
                ->visibleIn($perimeter)
                ->where('status', ProposalStatusEnum::Open)
                ->count(),
            'open_gaps' => $perimeter->role === RoleEnum::Owner
                ? app(GapReportQueryService::class)->openCount($perimeter)
                : 0,
        ];
    }
}
