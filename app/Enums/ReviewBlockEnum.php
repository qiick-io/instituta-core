<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an entry cannot be prepared or confirmed as the person chose it (#784). */
enum ReviewBlockEnum: string
{
    case FourEyes = 'four_eyes';
    case Permission = 'permission';
    case Expired = 'expired';
    case HighRiskAlone = 'high_risk_alone';
    case ConflictingChange = 'conflicting_change';
    case TooManyDocuments = 'too_many_documents';
    case Changed = 'changed';
    case ChangeUnavailable = 'change_unavailable';
}
