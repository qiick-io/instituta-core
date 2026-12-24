<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalActionEnum;
use App\Enums\ReviewBlockEnum;
use App\Models\AgentLesson;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Lesson drafts as entries of a decision set (#841). The approval itself runs every check of the lesson
 * page again: the exact text and evidence, the answer about removed checks, four-eyes and the issuer rule.
 *
 * @phpstan-type LessonText array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string, title: string}>}
 * @phpstan-type LessonDraft array{lesson: AgentLesson, text: LessonText, review_hash: string, digest: string}
 */
final readonly class AgentLessonDecisionService
{
    public function __construct(
        private AgentLessonService $lessons,
        private ReviewEligibilityService $eligibility,
        private NativePublishingPolicyService $policy,
        private ProposalTextScanService $scan,
    ) {}

    /**
     * The drafts this reader can see in full. One with a hidden task record or changed evidence is left
     * out: its own page says what is missing and what can still be done.
     *
     * @param  Collection<int, Proposal>  $entries  Open proposals at the lesson path.
     * @return array<string, LessonDraft> By proposal ID.
     */
    public function drafts(PerimeterData $perimeter, Collection $entries): array
    {
        $drafts = [];
        $policies = [];
        foreach ($entries as $entry) {
            $lesson = $entry->action === ProposalActionEnum::Create ? $this->lessons->forProposal($entry) : null;
            if ($lesson === null || ! $this->lessons->isReadable($perimeter, $lesson)) {
                continue;
            }

            $policies[$lesson->product_id] ??= $this->lessons->policyFingerprints($lesson)[0] ?? null;
            $text = $this->lessons->review($lesson, $perimeter, $policies[$lesson->product_id]);
            if ($text['evidence'] === null || ! isset($text['review_hash'])) {
                continue;
            }

            $reviewHash = $text['review_hash'];
            unset($text['review_hash']);
            // Written out for the agent and the person alike. The hash and the approval keep the stored bytes.
            foreach (['situation', 'what_happened', 'takeaway'] as $field) {
                $text[$field] = $this->scan->visible($text[$field]);
            }
            $text['evidence'] = array_map(fn (array $record): array => [...$record, 'title' => $this->scan->visible($record['title'])], $text['evidence']);
            $drafts[$entry->id] = [
                'lesson' => $lesson,
                'text' => $text,
                'review_hash' => $reviewHash,
                // The hash proves a review on the lesson page, so a set stores only a digest of it.
                'digest' => hash('sha256', 'lesson|'.$reviewHash),
            ];
        }

        return $drafts;
    }

    /**
     * Call it as the person. Null means that they may approve the draft.
     *
     * @param  Collection<int, Proposal>  $entries
     * @param  array<string, LessonDraft>  $drafts
     * @return array<string, ReviewBlockEnum|null>
     */
    public function blocks(PerimeterData $perimeter, User $person, Collection $entries, array $drafts): array
    {
        $entries = $entries->filter(static fn (Proposal $entry): bool => isset($drafts[$entry->id]))->values();
        $blocks = $this->eligibility->blocks($perimeter, $person, $entries);

        foreach ($entries as $entry) {
            $lesson = $drafts[$entry->id]['lesson'];
            $authorId = $entry->api_key_id === null ? $entry->proposedByPrincipal?->user_id : $entry->apiKey?->created_by;
            $blocks[$entry->id] ??= match (true) {
                ! $lesson->expires_at->isFuture() => ReviewBlockEnum::Expired,
                ($authorId === null || $authorId === $person->id) && $entry->source !== null
                    && $this->policy->hasAlternativeReviewer($person, $entry, $entry->source, null, $lesson) => ReviewBlockEnum::LessonIssuer,
                default => null,
            };
        }

        return $blocks;
    }
}
