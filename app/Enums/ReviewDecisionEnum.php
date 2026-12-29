<?php

declare(strict_types=1);

namespace App\Enums;

/** What a person chose for one entry of a decision set: a proposal, or a gap to dismiss. */
enum ReviewDecisionEnum: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case Dismiss = 'dismiss';
    case Archive = 'archive';
    case AnswerOnly = 'answer_only';
    case LinkedPr = 'linked_pr';

    public function isForGap(): bool
    {
        return $this !== self::Approve && $this !== self::Reject;
    }
}
