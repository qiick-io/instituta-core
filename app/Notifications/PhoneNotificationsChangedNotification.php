<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\BroadcastsWithDatabaseTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a person that a phone now receives their notifications, or that another account took it over. */
final class PhoneNotificationsChangedNotification extends Notification implements ShouldQueue
{
    use BroadcastsWithDatabaseTrait {
        via as private inAppChannels;
    }
    use Queueable;

    public function __construct(private readonly string $label, private readonly bool $isAdded)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', ...$this->inAppChannels($notifiable)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->isAdded ? __('A phone was added to your Instituta account') : __('A phone no longer gets your Instituta notifications'))
            ->line($this->isAdded
                ? __('":phone" now gets notifications when something waits for you.', ['phone' => $this->label])
                : __('Another account registered ":phone", so it no longer gets your notifications.', ['phone' => $this->label]));

        if ($this->isAdded) {
            $message->line(__('If you did not add it, remove it in your settings and change your password.'));
        }

        return $message->action(__('Open notification settings'), route('profile.edit').'#phone-notifications');
    }

    /** @return array{type: string, label: string, url: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->isAdded ? 'phone_added' : 'phone_taken_over',
            'label' => $this->label,
            'url' => route('profile.edit').'#phone-notifications',
        ];
    }
}
