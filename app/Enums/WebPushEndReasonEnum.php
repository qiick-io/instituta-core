<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a phone stopped receiving notifications. Recorded in the activity log. */
enum WebPushEndReasonEnum: string
{
    case Removed = 'removed';
    case SignedOut = 'signed_out';
    case SessionsRevoked = 'sessions_revoked';
    case Deactivated = 'deactivated';
    case Recovered = 'recovered';
    case FactorReset = 'factor_reset';
    case Gone = 'gone';
}
