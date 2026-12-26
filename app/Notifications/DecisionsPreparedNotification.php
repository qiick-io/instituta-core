<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ReviewDecisionSet;
use App\Notifications\Concerns\BroadcastsWithDatabaseTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** An agent prepared decisions that only this person can confirm. It names no proposal and quotes no text. */
final class DecisionsPreparedNotification extends Notification implements ShouldQueue
{
    use BroadcastsWithDatabaseTrait;
    use Queueable;

    public function __construct(private readonly ReviewDecisionSet $set)
    {
        $this->afterCommit();
    }

    /** @return array{type: string, decision_set_id: string, count: int, reference: string, url: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'decisions_prepared',
            'decision_set_id' => $this->set->id,
            'count' => $this->set->entries_count,
            'reference' => $this->set->reference(),
            'url' => route('review.decisions.show', $this->set),
        ];
    }
}
