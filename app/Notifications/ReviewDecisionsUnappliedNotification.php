<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ReviewDecisionSet;
use Illuminate\Notifications\Notification;

/** Records a missed approval in the inbox even while the worker is down. */
final class ReviewDecisionsUnappliedNotification extends Notification
{
    public function __construct(private readonly ReviewDecisionSet $set) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{type: string, decision_set_id: string, reference: string, url: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'review_decisions_unapplied',
            'decision_set_id' => $this->set->id,
            'reference' => $this->set->reference(),
            'url' => route('review.decisions.show', $this->set),
        ];
    }
}
