<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\GitCredential;
use App\Notifications\Concerns\BroadcastsWithDatabaseTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Warns organisation admins that a Git credential will expire soon (#492).
 */
class GitCredentialExpiringNotification extends Notification implements ShouldQueue
{
    use BroadcastsWithDatabaseTrait;
    use Queueable;

    public function __construct(
        public readonly GitCredential $credential,
        public readonly string $expiresAtIso,
        public readonly int $daysRemaining,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return array_values(array_unique([...$this->databaseAndBroadcastChannels(), 'mail']));
    }

    /**
     * @return list<string>
     */
    private function databaseAndBroadcastChannels(): array
    {
        $channels = ['database'];

        if ($this->shouldBroadcastRealtime()) {
            $channels[] = 'broadcast';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(trans_choice('Git credential expires in :days day|Git credential expires in :days days', $this->daysRemaining, ['days' => $this->daysRemaining]))
            ->line(__('The Git credential ":name" for :host expires on :date.', [
                'name' => $this->credential->name,
                'host' => $this->credential->host,
                'date' => $this->expiresAtIso,
            ]))
            ->action(__('Manage Git credentials'), route('repositories.index', ['tab' => 'connections', 'edit' => $this->credential->id]))
            ->line(__('Renew or replace it before syncs fail.'));
    }

    /**
     * @return array{type: string, organisation_id: string, git_credential_id: string, credential_name: string, host: string, expires_at: string, days_remaining: int, url: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'git_credential_expiring',
            'organisation_id' => $this->credential->organisation_id,
            'git_credential_id' => $this->credential->id,
            'credential_name' => $this->credential->name,
            'host' => $this->credential->host,
            'expires_at' => $this->expiresAtIso,
            'days_remaining' => $this->daysRemaining,
            'url' => route('repositories.index', ['tab' => 'connections', 'edit' => $this->credential->id]),
        ];
    }
}
