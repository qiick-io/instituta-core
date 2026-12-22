<?php

declare(strict_types=1);

namespace App\Enums;

/** What an agent recorded for a gap: a cited draft waiting for review, or no answer in the sources. */
enum GapTriageOutcomeEnum: string
{
    case Draft = 'draft';
    case Unanswered = 'unanswered';
}
