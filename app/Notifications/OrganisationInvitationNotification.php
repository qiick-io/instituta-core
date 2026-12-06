<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\EmailTemplateTypeEnum;
use App\Models\Organisation;
use App\Services\EmailTemplateService;
use App\Services\SettingsRepositoryService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email for a pending organisation invitation (contains the one-time accept URL).
 *
 * Sent synchronously so the plain token never sits in a queued `jobs` payload.
 * The plain token appears only in the URL; it is never logged here.
 * Copy comes from EmailTemplateService (defaults + instance-admin overrides).
 */
final class OrganisationInvitationNotification extends Notification
{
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
        $locale = is_string($this->locale) && $this->locale !== ''
            ? $this->locale
            : app(SettingsRepositoryService::class)->defaultLanguage();

        return app(EmailTemplateService::class)->mailMessage(
            EmailTemplateTypeEnum::Invitation,
            $locale,
            [
                'app_name' => app(SettingsRepositoryService::class)->appName(),
                'organization_name' => $this->organisation->name,
                'url' => $this->acceptUrl,
            ],
        );
    }
}
