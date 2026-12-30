<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\GapReport;
use Illuminate\Notifications\Notification;

/** Points to the confirmed reply. The presenter only reads it for the original reporter. */
final class GapAnsweredNotification extends Notification
{
    public function __construct(private readonly GapReport $gap) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{type: string, organisation_id: string, gap_report_id: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'gap_answered',
            'organisation_id' => $this->gap->organisation_id,
            'gap_report_id' => $this->gap->id,
        ];
    }
}
