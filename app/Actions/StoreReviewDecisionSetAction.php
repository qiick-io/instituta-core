<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ReviewDecisionData;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;

/** Stores the choices an agent or a person collected, pinned to what the server described. Call it in the transaction that holds the organisation lock. */
final readonly class StoreReviewDecisionSetAction
{
    private const int INSERT_CHUNK_SIZE = 50;

    /**
     * @param  array<string, mixed>  $attributes  The scope, the person and where the set was prepared.
     * @param  non-empty-list<ReviewDecisionData>  $decisions
     * @param  array<string, string>  $digests  By proposal or gap ID.
     * @param  array<string, string>  $versions  Agent-visible lesson preview versions, by proposal ID.
     */
    public function execute(array $attributes, #[\SensitiveParameter] array $decisions, array $digests, array $versions = [], ReviewDecisionSetStateEnum $state = ReviewDecisionSetStateEnum::Waiting): ReviewDecisionSet
    {
        $set = (new ReviewDecisionSet)->forceFill([
            ...$attributes,
            'state' => $state,
            'entries_count' => count($decisions),
            'expires_at' => now()->addMinutes(ReviewDecisionSet::LIFETIME_MINUTES),
        ]);
        $set->save();

        $entries = array_map(static fn (ReviewDecisionData $decision, int $position): array => [
            'organisation_id' => $set->organisation_id,
            'review_decision_set_id' => $set->id,
            'position' => $position,
            'proposal_id' => $decision->proposalId,
            'gap_report_id' => $decision->gapId,
            'decision' => $decision->decision,
            'note' => $decision->note,
            'is_marked_removing_check' => $decision->isMarkedRemovingCheck ?: null,
            'lesson_review_version' => $versions[$decision->proposalId ?? ''] ?? null,
            'digest' => $digests[$decision->proposalId ?? $decision->gapId ?? ''],
            'payload' => $decision->gapDetails,
        ], $decisions, array_keys($decisions));
        foreach (array_chunk($entries, self::INSERT_CHUNK_SIZE) as $chunk) {
            ReviewDecisionEntry::query()->fillAndInsert($chunk);
        }

        return $set;
    }
}
