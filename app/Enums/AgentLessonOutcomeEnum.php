<?php

declare(strict_types=1);

namespace App\Enums;

/** What a follow-up task showed about a published lesson. */
enum AgentLessonOutcomeEnum: string
{
    case Repeated = 'repeated';
    case NewMistake = 'new_mistake';
    /** The lesson arrived first, was followed, and the mistake stayed away. */
    case Helped = 'helped';
    /** The lesson arrived first and was followed, without a claim that a mistake was avoided. */
    case Applied = 'applied';
    /** The lesson arrived but did not fit the task. */
    case NotHelped = 'not_helped';
}
