<?php

declare(strict_types=1);

namespace App\Enums;

enum AgentLessonRecallStatusEnum: string
{
    case Available = 'available';
    case Disabled = 'disabled';
    case Ended = 'ended';
    case Expired = 'expired';
    case Legacy = 'legacy';
    case Suspended = 'suspended';
    case NeedsReview = 'needs_review';
    case EvidenceUnavailable = 'evidence_unavailable';
}
