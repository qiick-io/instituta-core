<?php

declare(strict_types=1);

namespace App\Data;

/** Duration of one lesson decision. Seconds are null when the review could not be timed. */
final readonly class AgentLessonReviewTimeData
{
    public function __construct(public ?int $seconds, public bool $isGrouped) {}
}
