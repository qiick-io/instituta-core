<?php

declare(strict_types=1);

namespace App\Enums;

/** A decision set holds review decisions or admin changes, never both, and is read and confirmed with that scope. */
enum ReviewDecisionPurposeEnum: string
{
    case Review = 'review';
    case Admin = 'admin';
}
