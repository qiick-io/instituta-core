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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Closes a gap draft inside the transaction that decides its proposal (#753). Acceptance converts
 * the gaps it answers. A rejection leaves them open.
 */
final readonly class SettleGapDraftAction
{
    private const int MAX_INHERITED_ROWS = 5000;

    private const int INSERT_CHUNK = 500;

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
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A source this draft cites was removed or the draft no longer has independent evidence. Reject it and draft the change again.');
        }

        // From now on the item keeps the audience of its sources. A repository item is limited before the change merges.
        $derivedItemId = $proposal->item_revision_id === null
            ? Item::query()->useWritePdo()->where('source_id', $proposal->source_id)->where('path', $proposal->path)->value('id')
            : ItemRevision::query()->useWritePdo()->whereKey($proposal->item_revision_id)->value('item_id');
        if (! is_string($derivedItemId)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The item this draft changes is no longer available. Reject it and draft the change again.');
        }
        EvidenceDependency::query()->where('proposal_id', $proposal->id)->update(['derived_item_id' => $derivedItemId]);
        $this->passOnSources($proposal, $derivedItemId);

        GapReport::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)
            ->whereKey(GapTriage::query()->where('proposal_id', $proposal->id)->pluck('gap_report_id')->all())
            ->orderBy('id')->lockForUpdate()->get()
            // An owner may have dismissed one while the draft waited.
            ->where('status', GapReportStatusEnum::Open)
            ->each(fn (GapReport $gapReport): GapReport => $this->decide->execute($gapReport, $reviewer, $proposal));
    }

    /**
     * Text already drafted from this item inherits the sources the item gains now. Every descendant
     * names the item itself, so one lookup finds them all, and the write stays bounded.
     */
    private function passOnSources(Proposal $proposal, string $itemId): void
    {
        $sourceIds = EvidenceDependency::query()->useWritePdo()->where('proposal_id', $proposal->id)->where('cited_item_id', '<>', $itemId)->get()
            ->map(static fn (EvidenceDependency $source): string => $source->cited_item_id)->all();
        $descendants = EvidenceDependency::query()->useWritePdo()->where('organisation_id', $proposal->organisation_id)->where('cited_item_id', $itemId)
            ->where(static fn (Builder $derived) => $derived->whereNull('derived_item_id')->orWhere('derived_item_id', '<>', $itemId))
            ->limit(self::MAX_INHERITED_ROWS + 1)->get();
        if ($descendants->count() * count($sourceIds) > self::MAX_INHERITED_ROWS) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Too much text was drafted from this item to add these sources to it. Reject the draft and write the answer in a new document.');
        }

        $rows = $descendants->flatMap(static fn (EvidenceDependency $descendant): array => array_map(static fn (string $sourceId): array => [
            'id' => Str::uuid7()->toString(), 'organisation_id' => $descendant->organisation_id, 'proposal_id' => $descendant->proposal_id,
            'cited_item_id' => $sourceId, 'derived_item_id' => $descendant->derived_item_id, 'is_direct' => false, 'created_at' => now(), 'updated_at' => now(),
        ], array_values(array_filter($sourceIds, static fn (string $sourceId): bool => $sourceId !== $descendant->derived_item_id))));
        foreach ($rows->chunk(self::INSERT_CHUNK) as $chunk) {
            // A descendant can already name one of the sources.
            EvidenceDependency::query()->insertOrIgnore($chunk->values()->all());
        }
    }
}
