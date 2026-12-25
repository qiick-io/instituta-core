<?php

declare(strict_types=1);

namespace App\Enums;

/** What the agent learns about the notification for a new decision set. Queued does not mean that the phone received it. */
enum DecisionNotificationEnum: string
{
    case Queued = 'queued';
    case NoDevice = 'no_device';
    case Limited = 'limited';
    case Off = 'off';
}
