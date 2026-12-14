<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Outcome of turning an accepted proposal into a reviewable git change (#53).
 */
enum ProposalMaterialisationStatusEnum: string
{
    case Applied = 'applied';
    case Pending = 'pending';
    case Materialised = 'materialised';
    case LocalReview = 'local_review';
    case Failed = 'failed';

    /** The file (or the edited section) changed after the author read it; nothing was written (#198). */
    case Conflict = 'conflict';

    /** A later sync found the proposed change in the source: the branch / PR was merged (#199). */
    case Merged = 'merged';
}
