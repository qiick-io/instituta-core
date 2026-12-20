<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the account holder why their browser was signed out. */
final class IdentityConfirmationEndedNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Instituta signed out a browser'))
            ->line(__('A browser session ended after repeated attempts to confirm your identity.'))
            ->action(__('Sign in to Instituta'), route('login'));
    }
}
