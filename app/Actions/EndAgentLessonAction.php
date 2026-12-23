<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\EndAgentLessonData;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonEvidenceService;
use App\Services\AgentLessonService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalContentScreeningService;
use App\Services\PublishedLessonReviewService;
use Illuminate\Support\Facades\DB;

/**
 * Closes a published lesson for good: a rule replaces it, or its cause was fixed at the source.
 * The rule is written, reviewed and published elsewhere. This only links it and stops delivery.
 */
final readonly class EndAgentLessonAction
{
    public function __construct(
        private PublishedLessonReviewService $reviews,
        private AgentLessonService $lessons,
        private AgentLessonCaseService $cases,
        private AgentLessonEndingService $endings,
        private AgentLessonEvidenceService $evidence,
        private NativePublishingPolicyService $publishing,
        private ProposalContentScreeningService $screening,
        private ActivityEventLoggerService $audit,
    ) {}

    public function execute(PerimeterData $perimeter, string $proposalId, User $reviewer, EndAgentLessonData $decision): void
    {
        $this->screening->assertSafe([$decision->note]);
        $this->screening->assertNoInlineCredentials([(string) $decision->note]);
        $this->reviews->decide($perimeter, $proposalId, function (Proposal $proposal, AgentLesson $lesson) use ($perimeter, $reviewer, $decision): void {
            Organisation::query()->lockForUpdate()->findOrFail($lesson->organisation_id);
            if (! $this->endings->isEnabled($lesson) || ! $this->lessons->isReadable($perimeter, $lesson)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Closing this lesson requires lesson capture and access to its task record.');
            }

            $isPromotion = $decision->ending === AgentLessonEndingEnum::PromotedToRule;
            $source = Source::query()->useWritePdo()->findOrFail($lesson->source_id);
            $isSoleReviewer = ! $this->publishing->hasAlternativeReviewer($reviewer, $proposal, $source, Item::query()->useWritePdo()->find($lesson->item_id), null);
            $attributes = $isPromotion
                ? $this->promotion($perimeter, $lesson, $decision, $isSoleReviewer)
                : $this->fix($perimeter, $decision);
            DB::table('agent_lesson_endings')->insert([
                'lesson_id' => $lesson->id, 'ending' => $decision->ending->value, ...$attributes,
                'is_sole_reviewer' => $isSoleReviewer, 'note' => $decision->note,
                'ended_by_principal_id' => $perimeter->principalId, 'ended_at' => now('UTC'),
            ]);
            $event = 'lesson.'.$decision->ending->value;
            $this->audit->logDurably('brain', $event, $event, $reviewer, [
                'organisation_id' => $lesson->organisation_id,
                'product_id' => $lesson->product_id,
                'lesson_id' => $lesson->id,
                'revision_id' => $lesson->native_revision_id,
                'reference_item_id' => $attributes['reference_item_id'],
                'is_sole_reviewer' => $isSoleReviewer,
            ], $proposal);
        });
    }

    /** @return array{reference_item_id: string, case_item_ids: string, improvement: string} */
    private function promotion(PerimeterData $perimeter, AgentLesson $lesson, EndAgentLessonData $decision, bool $isSoleReviewer): array
    {
        $rule = $this->endings->governingRule($perimeter, $lesson, (string) $decision->reference)
            ?? throw $this->invalid('Name a published rule or decision that governs this product. Write it in the normal workflow first, and lift any context freeze.');

        $cases = $this->cases->rows($lesson->id, isLocking: true);
        $chosen = $cases->whereIn('task_item_id', $decision->caseItemIds);
        $readable = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', $chosen->pluck('task_item_id'))->count();
        if ($chosen->count() < AgentLessonEndingService::MIN_CASES || $readable !== $chosen->count()) {
            throw $this->invalid('Choose at least three separate cases of this lesson that you can read.');
        }
        if (! $isSoleReviewer && $this->cases->operatorCount($lesson, $chosen) < AgentLessonEndingService::MIN_OPERATORS) {
            throw $this->invalid('Another reviewer is eligible here, so the cases must come from at least two operators.');
        }

        $better = $this->endings->entry($perimeter, (string) $decision->improvementReference);
        $pin = $better === null || $cases->contains('task_item_id', $better->id) || $better->id === $rule->id
            ? null : $this->evidence->pin($better, $perimeter);

        return [
            'reference_item_id' => $rule->id,
            'case_item_ids' => $chosen->pluck('task_item_id')->toJson(),
            'improvement' => json_encode($pin ?? throw $this->invalid('Name the task record of one better result. It cannot be one of the cases.'), JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array{reference_item_id: string|null} */
    private function fix(PerimeterData $perimeter, EndAgentLessonData $decision): array
    {
        if (trim((string) $decision->note) === '') {
            throw $this->invalid('Say what was fixed.');
        }
        $entry = $decision->reference === null ? null : $this->endings->entry($perimeter, $decision->reference)
            ?? throw $this->invalid('The corrected entry is not available in your perimeter.');

        return ['reference_item_id' => $entry?->id];
    }

    private function invalid(string $message): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::InvalidChange, $message);
    }
}
