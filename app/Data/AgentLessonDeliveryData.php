<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\AgentLesson;

/** Carries snapshot-selected evidence until its session delivery can be claimed. */
final readonly class AgentLessonDeliveryData
{
    /**
     * @param  array{lesson_id: string, activity_type: string, outcome_kind: string, markdown: string, trust: string, authority: string, citation: array{path: string, section: string, revision_id: string|null}, token_estimate: int}  $evidence
     * @param  non-empty-list<int|float>  $score
     */
    public function __construct(
        public AgentLesson $lesson,
        public array $evidence,
        public array $score,
    ) {}
}
