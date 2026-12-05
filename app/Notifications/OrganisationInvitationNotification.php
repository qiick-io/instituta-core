<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Organisation;
use App\Services\SettingsRepositoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email for a pending organisation invitation (contains the one-time accept URL).
 *
 * The plain token appears only in the URL; it is never logged here.
 */
final class OrganisationInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly Organisation $organisation,
        private readonly string $acceptUrl,
        ?string $preferredLocale = null,
    ) {
        if ($preferredLocale !== null && $preferredLocale !== '') {
            $this->locale($preferredLocale);
        }
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appName = app(SettingsRepositoryService::class)->appName();

        return (new MailMessage)
            ->subject(__('You are invited to :app', ['app' => $appName]))
            ->line(__('You have been invited to join :organisation on :app.', [
                'organisation' => $this->organisation->name,
                'app' => $appName,
            ]))
            ->action(__('Accept invitation'), $this->acceptUrl)
            ->line(__('This link expires and can be used only once.'));
    }
}
