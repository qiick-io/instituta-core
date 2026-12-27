<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Exceptions\ContractException;
use App\Models\GapReport;
use App\Models\User;
use App\Services\GapReportQueryService;
use Illuminate\Support\Facades\DB;

/**
 * Dismisses several open gap reports of one perimeter in a single owner action.
 */
final readonly class DismissGapsAction
{
    public function __construct(
        private GapReportQueryService $gapReports,
        private DecideGapReportAction $decide,
    ) {}

    /**
     * Refuses the whole batch when any ID is missing from the perimeter or already closed.
     *
     * @param  list<string>  $gapIds
     *
     * @throws ContractException
     */
    public function execute(PerimeterData $perimeter, User $owner, array $gapIds): void
    {
        DB::transaction(function () use ($perimeter, $gapIds, $owner): void {
            $reports = $this->gapReports->visibleIn(
                $perimeter,
                GapReport::query()->whereKey($gapIds)->orderBy('id')->lockForUpdate(),
            );
            abort_unless($reports->count() === count($gapIds), 404);

            if ($reports->contains(static fn (GapReport $gapReport): bool => $gapReport->status !== GapReportStatusEnum::Open)) {
                throw new ContractException(ContractErrorCodeEnum::InvalidChange, __('One or more selected gaps are already closed.'));
            }

            foreach ($reports as $report) {
                // The visibility query redacts related references in memory. Keep the stored references.
                $report->setRawAttributes($report->getRawOriginal(), sync: true);
                $this->decide->execute($report, $owner);
            }
        });
    }
}
