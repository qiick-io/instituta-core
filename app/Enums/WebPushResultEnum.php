<?php

declare(strict_types=1);

namespace App\Enums;

/** What became of one message to a push service. */
enum WebPushResultEnum: string
{
    case Sent = 'sent';
    /** The phone withdrew its permission or removed the app. */
    case Gone = 'gone';
    case Retry = 'retry';
    case Refused = 'refused';
}
