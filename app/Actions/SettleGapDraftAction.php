<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\GapReport;
use App\Models\GapTriage;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Models\User;

/**
 * Closes a gap draft inside the transaction that decides its proposal (#753). Acceptance converts
 * the gaps it answers. A rejection leaves them open.
 */
final readonly class SettleGapDraftAction
{
    public function __construct(private DecideGapReportAction $decide = new DecideGapReportAction) {}

    public function execute(Proposal $proposal, User $reviewer): void
    {
        // Quotes are copies of source text and keep the retention of the draft body.
        if ($proposal->body === null) {
            ProposalCitation::query()->where('proposal_id', $proposal->id)->update(['quote' => null]);
        }

        if ($proposal->status !== ProposalStatusEnum::Accepted) {
            return;
        }

        GapReport::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)
            ->whereKey(GapTriage::query()->where('proposal_id', $proposal->id)->pluck('gap_report_id')->all())
            ->orderBy('id')->lockForUpdate()->get()
            // An owner may have dismissed one while the draft waited.
            ->where('status', GapReportStatusEnum::Open)
            ->each(fn (GapReport $gapReport): GapReport => $this->decide->execute($gapReport, $reviewer, $proposal));
    }
}
