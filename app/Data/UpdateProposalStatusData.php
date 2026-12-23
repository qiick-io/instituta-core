<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ProposalStatusEnum;

/**
 * Validated status transition for an open proposal (accept / reject).
 */
readonly class UpdateProposalStatusData
{
    public function __construct(
        public ProposalStatusEnum $status,
        public ?string $note = null,
        public ?string $lessonReviewHash = null,
        public ?bool $isLessonRemovingCheck = null,
        public ?AgentLessonReviewTimeData $lessonReviewTime = null,
        /** The published lesson whose mistake a rejected draft repeats. */
        public ?string $repeatedLessonId = null,
    ) {}
}
