<?php

declare(strict_types=1);

namespace App\Enums;

/** Whether the lesson reached the task before its outcome. Unknown when the draft named no session. */
enum AgentLessonDeliveryStateEnum: string
{
    case Before = 'delivered_before';
    case After = 'delivered_after';
    case NotDelivered = 'not_delivered';
    case Unknown = 'unknown';
}
