<?php

declare(strict_types=1);

namespace App\Enums;

/** What prompted an agent to draft a lesson. Each source has its own product switch. */
enum AgentLessonSignalEnum: string
{
    case UserCorrection = 'user_correction';
    case ReopenedTicket = 'reopened_ticket';
    case FailedTest = 'failed_test';
    case ReviewComment = 'review_comment';

    public function settingKey(): string
    {
        return 'is_agent_lesson_'.$this->value.'_draft_enabled';
    }
}
