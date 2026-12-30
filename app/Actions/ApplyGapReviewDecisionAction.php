<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ReviewDecisionEnum;
use App\Exceptions\ContractException;
use App\Models\GapReport;
use App\Models\ReviewDecisionEntry;
use App\Models\User;
use App\Notifications\GapAnsweredNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\GapReplyAudienceService;
use App\Services\GapReviewDecisionService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\ReviewDecisionSetService;

/**
 * Applies one selected gap entry inside the confirmed review worker's write transaction.
 *
 * @phpstan-import-type GapDetails from ReviewDecisionData
 */
final readonly class ApplyGapReviewDecisionAction
{
    public function __construct(
        private DecideGapReportAction $dismiss,
        private GapReviewDecisionService $decisions,
        private GapReplyAudienceService $replies,
        private McpGapReviewService $gaps,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(ReviewDecisionEntry $entry, User $person, ?McpReviewActorData $actor): void
    {
        $gap = GapReport::query()->lockForUpdate()->find($entry->gap_report_id);
        // A report may close between the worker's visibility check and the write lock.
        if ($gap === null || $gap->status !== GapReportStatusEnum::Open || ! hash_equals($entry->digest, ReviewDecisionSetService::gapDigest($gap))) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'This gap report changed or is no longer open.');
        }

        if ($entry->decision === ReviewDecisionEnum::Dismiss) {
            $this->dismiss->execute($gap, $person);

            return;
        }

        $visible = $actor === null ? $gap : $this->gaps->visible($actor, [$gap->id], isOpenRequired: true)->firstOrFail();
        /** @var GapDetails $details */
        $details = $entry->payload ?? [];
        $this->decisions->assertUsable($actor, $visible, $entry->decision, $details);

        [$status, $event] = match ($entry->decision) {
            ReviewDecisionEnum::Archive => [GapReportStatusEnum::Dismissed, 'archive'],
            ReviewDecisionEnum::AnswerOnly => [GapReportStatusEnum::Answered, 'answer_only'],
            ReviewDecisionEnum::LinkedPr => [GapReportStatusEnum::Open, 'linked_pr'],
            default => throw new \LogicException('Expected a gap review decision.'),
        };
        $sourceId = $details['source_id'] ?? null;
        if ($entry->decision === ReviewDecisionEnum::AnswerOnly) {
            assert($actor !== null); // Only a credential can prepare a reply and determine its audience.
            $details = [
                'answer' => $details['answer'] ?? '',
                'citation_item_ids' => array_values(array_unique(array_map(strtolower(...), array_column($details['citations'] ?? [], 'item_id')))),
                'reply_audience' => $this->replies->minimumAudience($actor->keyPerimeter),
            ];
        }
        unset($details['source_id']);
        $gap->forceFill([
            'status' => $status,
            'resolution' => $details,
            'resolution_source_id' => $sourceId === null ? null : strtolower((string) $sourceId),
            'decided_by_user_id' => $person->id,
            'decided_at' => $status === GapReportStatusEnum::Open ? null : now(),
        ])->save();
        if ($status === GapReportStatusEnum::Answered) {
            $reporter = $gap->reporter()->active()->first()?->user;
            if ($reporter?->is_active === true) {
                $reporter->notify(new GapAnsweredNotification($gap));
            }
        }
        $this->activity->gapReport($event, $gap, $person, [
            'organisation_id' => $gap->organisation_id,
            'gap_report_id' => $gap->id,
            'api_key_id' => $actor?->key->id,
            'source_id' => $gap->resolution_source_id,
        ]);
    }
}
