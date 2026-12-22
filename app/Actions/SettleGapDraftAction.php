<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\EvidenceDependency;
use App\Models\GapReport;
use App\Models\GapTriage;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Models\User;
use App\Services\GapDraftPolicyService;

/**
 * Closes a gap draft inside the transaction that decides its proposal (#753). Acceptance converts
 * the gaps it answers. A rejection leaves them open.
 */
final readonly class SettleGapDraftAction
{
    public function __construct(private DecideGapReportAction $decide = new DecideGapReportAction) {}

    public function execute(Proposal $proposal, User $reviewer): void
    {
        if (! GapDraftPolicyService::isGapDraft($proposal)) {
            return;
        }

        // Quotes are copies of source text and keep the retention of the draft body.
        if ($proposal->body === null) {
            ProposalCitation::query()->where('proposal_id', $proposal->id)->update(['quote' => null]);
        }

        if ($proposal->status !== ProposalStatusEnum::Accepted) {
            return;
        }

        if (! app(GapDraftPolicyService::class)->hasLiveEvidence($proposal)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A source this draft cites was removed. Reject it and draft the change again.');
        }

        // From now on the item keeps the audience of its sources. A repository item is limited before the change merges.
        $derivedItemId = $proposal->item_revision_id === null
            ? Item::query()->useWritePdo()->where('source_id', $proposal->source_id)->where('path', $proposal->path)->value('id')
            : ItemRevision::query()->useWritePdo()->whereKey($proposal->item_revision_id)->value('item_id');
        if (! is_string($derivedItemId)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The item this draft changes is no longer available. Reject it and draft the change again.');
        }
        EvidenceDependency::query()->where('proposal_id', $proposal->id)->update(['derived_item_id' => $derivedItemId]);

        GapReport::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)
            ->whereKey(GapTriage::query()->where('proposal_id', $proposal->id)->pluck('gap_report_id')->all())
            ->orderBy('id')->lockForUpdate()->get()
            // An owner may have dismissed one while the draft waited.
            ->where('status', GapReportStatusEnum::Open)
            ->each(fn (GapReport $gapReport): GapReport => $this->decide->execute($gapReport, $reviewer, $proposal));
    }
}
