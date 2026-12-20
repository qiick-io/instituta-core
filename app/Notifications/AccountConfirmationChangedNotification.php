<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Alerts the account holder after an email address or authenticator changes. */
final class AccountConfirmationChangedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(private readonly bool $emailChanged = false)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Instituta account security changed'))
            ->line($this->emailChanged
                ? __('The email address on your Instituta account changed.')
                : __('A confirmation method on your Instituta account changed.'))
            ->line(__('If you did not make this change, contact your Instituta administrator.'));
    }
}
