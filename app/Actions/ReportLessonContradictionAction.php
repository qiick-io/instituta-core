<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\ReportGapData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportKindEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonService;
use App\Services\PublishedLessonReviewService;

/** Files a contradiction gap that names the lesson and the rule. The rule applies meanwhile. */
final readonly class ReportLessonContradictionAction
{
    // Server text only: the lesson's prose is visible to fewer people than the gap list.
    private const string SUMMARY = 'An agent lesson contradicts a governing rule. The rule applies until an owner decides.';

    public function __construct(
        private PublishedLessonReviewService $reviews,
        private AgentLessonEndingService $endings,
        private AgentLessonService $lessons,
        private ReportGapAction $report,
    ) {}

    public function execute(PerimeterData $perimeter, string $proposalId, User $reviewer, string $ruleReference): void
    {
        $related = [];
        $this->reviews->decide($perimeter, $proposalId, function (Proposal $proposal, AgentLesson $lesson) use ($perimeter, $ruleReference, &$related): void {
            if (! $this->endings->isEnabled($lesson) || ! $this->lessons->isReadable($perimeter, $lesson)) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Reporting on this lesson requires lesson capture and access to its task record.');
            }
            $rule = $this->endings->governingRule($perimeter, $lesson, $ruleReference)
                ?? throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Name a published rule or decision that governs this product. A context freeze must be lifted first.');
            $related = [
                ['item' => (string) $lesson->item_id, 'anchor' => AgentLessonService::ANCHOR],
                ['item' => $rule->id, 'anchor' => null],
            ];
        });

        $this->report->execute($perimeter, null, new ReportGapData(GapReportKindEnum::Contradiction, self::SUMMARY, related: $related), 'web', actor: $reviewer);
    }
}
