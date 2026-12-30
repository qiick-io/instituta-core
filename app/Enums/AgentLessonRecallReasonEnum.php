<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a context answer carries no lessons. It describes the credential and the call, never a lesson the caller cannot read. */
enum AgentLessonRecallReasonEnum: string
{
    case NoneMatched = 'none_matched';
    case NonePublished = 'none_published';
    case NoSnapshot = 'no_snapshot';
    case ActivityFiltered = 'activity_filtered';
    case BudgetUsed = 'budget_used';
    case ProductRequired = 'product_required';
    case RecallOff = 'recall_off';
    case Unavailable = 'unavailable';
    case NotPermitted = 'not_permitted';
}
