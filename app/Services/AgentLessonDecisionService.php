<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalActionEnum;
use App\Enums\ReviewBlockEnum;
use App\Models\AgentLesson;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Lesson drafts as entries of a decision set (#841). The approval itself runs every check of the lesson
 * page again: the exact text and evidence, the answer about removed checks, four-eyes and the issuer rule.
 *
 * @phpstan-type LessonText array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string, title: string}>, product_name: string}
 *
 * @phpstan-import-type ScoredCase from AgentLessonReviewCaseService
 *
 * @phpstan-type LessonDraft array{lesson: AgentLesson, text: LessonText, cases: list<ScoredCase>, review_hash: string, digest: string}
 */
final readonly class AgentLessonDecisionService
{
    public function __construct(
        private AgentLessonService $lessons,
        private ReviewEligibilityService $eligibility,
        private NativePublishingPolicyService $policy,
        private ProposalTextScanService $scan,
        private AgentLessonReviewCaseService $cases,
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
        $lessons = $this->visibleLessons($perimeter, $entries->where('action', ProposalActionEnum::Create));
        $evidence = $this->lessons->readableEvidence($perimeter, $lessons->values());
        $policies = $this->lessons->reviewPolicies($lessons->filter(static fn (AgentLesson $lesson): bool => isset($evidence[$lesson->id]))->values());
        $products = $this->productNames($entries);
        $cases = $this->cases->visible($perimeter, $lessons);

        $drafts = [];
        foreach ($entries as $entry) {
            $lesson = $lessons->get($entry->id);
            if ($lesson === null || ! isset($evidence[$lesson->id], $policies[$lesson->id])) {
                continue;
            }

            $text = $this->lessons->review($lesson, $perimeter, policy: $policies[$lesson->id], evidence: $evidence[$lesson->id], cases: $cases[$lesson->id] ?? []);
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
            $text['product_name'] = $this->scan->visible((string) $products->get($lesson->product_id));
            $drafts[$entry->id] = [
                'lesson' => $lesson,
                'text' => $text,
                'cases' => $cases[$lesson->id] ?? [],
                'review_hash' => $reviewHash,
                // The hash proves a review on the lesson page, so a set stores only a digest of it.
                'digest' => hash('sha256', 'lesson|'.$reviewHash),
            ];
        }

        return $drafts;
    }

    /**
     * Why drafts() left out these entries. It gives away no text.
     *
     * @param  Collection<int, Proposal>  $entries
     * @return array<string, ReviewBlockEnum> By proposal ID.
     */
    public function undecidableReasons(Collection $entries): array
    {
        $lessons = $entries->isEmpty() ? collect() : AgentLesson::query()->useWritePdo()->whereIn('proposal_id', $entries->pluck('id')->all())->get()->keyBy('proposal_id');

        return $entries->mapWithKeys(function (Proposal $entry) use ($lessons): array {
            $lesson = $lessons->get($entry->id);

            return [$entry->id => match (true) {
                // The removal of a published lesson has no draft to show.
                $entry->action !== ProposalActionEnum::Create => ReviewBlockEnum::ChangeUnavailable,
                $lesson !== null && $this->lessons->isOriginGone($lesson) => ReviewBlockEnum::LessonRecordDeleted,
                default => ReviewBlockEnum::LessonRecordUnavailable,
            }];
        })->all();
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

    /**
     * What tells the lessons of a list apart. The takeaway of one whose task records the reader cannot see stays out.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, array{takeaway: string|null, product_name: string}> By proposal ID.
     */
    public function labels(PerimeterData $perimeter, array $proposalIds): array
    {
        $entries = $proposalIds === [] ? new Collection : Proposal::query()->whereKey($proposalIds)->get()->toBase();
        $names = $this->productNames($entries);
        $lessons = $this->visibleLessons($perimeter, $entries);
        $evidence = $this->lessons->readableEvidence($perimeter, $lessons->values());

        return $entries->mapWithKeys(function (Proposal $entry) use ($names, $lessons, $evidence): array {
            $lesson = $lessons->get($entry->id);
            // A lesson from before evidence was required has none to check.
            $isReadable = $lesson !== null && ($lesson->evidence === null || isset($evidence[$lesson->id]));

            return [$entry->id => ['takeaway' => $isReadable ? $this->scan->visible($lesson->takeaway) : null, 'product_name' => $this->scan->visible((string) $names->get((string) $entry->product_id))]];
        })->all();
    }

    /**
     * @param  Collection<int, Proposal>  $entries
     * @return Collection<string, AgentLesson> Those whose task record this reader can see, by proposal ID.
     */
    private function visibleLessons(PerimeterData $perimeter, Collection $entries): Collection
    {
        return $this->lessons->readable($perimeter, AgentLesson::query()->useWritePdo()->whereIn('proposal_id', $entries->pluck('id')->all())->get()->toBase())
            ->keyBy('proposal_id');
    }

    /**
     * @param  Collection<int, Proposal>  $entries
     * @return Collection<string, string>
     */
    private function productNames(Collection $entries): Collection
    {
        return Product::query()->whereKey($entries->pluck('product_id')->filter()->unique()->values()->all())->pluck('name', 'id');
    }
}
