<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Proposal;

/**
 * What waits for a person in the session scope (#255): open proposals of the scope and of its
 * products, and for owners open gap reports. Drives the Review tabs and the sidebar badge.
 *
 * Counts are always fresh so a revoked seat or grant takes effect on the next request; the
 * deferred Inertia share keeps them off the first paint. Bound scoped with a per-request memo
 * so share and page controllers that ask twice in one request do not re-run the COUNTs.
 */
final class ReviewCountsService
{
    /** @var array<string, array{open_proposals: int, open_gaps: int}> */
    private array $memo = [];

    /**
     * @return array{open_proposals: int, open_gaps: int}
     */
    public function counts(?PerimeterData $perimeter): array
    {
        if ($perimeter === null) {
            return ['open_proposals' => 0, 'open_gaps' => 0];
        }

        $key = implode(':', [
            $perimeter->principalId,
            $perimeter->scopeType->value,
            $perimeter->scopeId,
            $perimeter->role->value,
        ]);

        return $this->memo[$key] ??= [
            'open_proposals' => Proposal::query()->visibleIn($perimeter)->open()->count()
                + ($perimeter->scopeType === ScopeTypeEnum::Product ? 0 : Proposal::query()->lessonsBelow($perimeter)->open()->count()
                    + Proposal::query()->ordinaryBelow($perimeter)->open()->count()),
            'open_gaps' => $perimeter->role === RoleEnum::Owner
                ? app(GapReportQueryService::class)->openCount($perimeter)
                : 0,
        ];
    }
}
