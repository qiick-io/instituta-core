<?php

declare(strict_types=1);

namespace App\Enums;

/** Expired is derived from the clock and never stored. */
enum ReviewDecisionSetStateEnum: string
{
    case Preparing = 'preparing';
    case Waiting = 'waiting';
    case Queued = 'queued';
    case Processing = 'processing';
    case Confirmed = 'confirmed';
    case Unapplied = 'unapplied';
    case Expired = 'expired';
    case Stale = 'stale';
    /** The person stopped a set they did not ask for. */
    case Cancelled = 'cancelled';
}
