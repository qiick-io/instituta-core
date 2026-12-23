<?php

declare(strict_types=1);

namespace App\Enums;

/** How a person closed a lesson. An ended lesson is never delivered again. */
enum AgentLessonEndingEnum: string
{
    case PromotedToRule = 'promoted_to_rule';
    case FixedAtSource = 'fixed_at_source';
}
