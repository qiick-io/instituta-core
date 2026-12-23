<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Middleware\SetPermissionsTeamJobMiddleware;
use App\Services\NotifyOrganisationUsersService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells the people of an organisation about one event, in batches, and hands over to a new job so
 * that other work gets its turn. A retry skips everyone who already has the notification.
 */
final class NotifyOrganisationUsersJob implements ShouldQueue
{
    use Queueable;

    private const int BATCH_SIZE = 200;

    private const int BUDGET_SECONDS = 30;

    public int $tries = 4;

    /** Well below the `retry_after` of the queue connections (360 seconds by default). */
    public int $timeout = 80;

    /** The proposal, report or source is gone, so there is nothing left to announce. */
    public bool $deleteWhenMissingModels = true;

    public readonly string $fanOutId;

    public function __construct(
        public readonly string $organisationId,
        public readonly Notification $notification,
        ?string $fanOutId = null,
        public readonly int $afterUserId = 0,
    ) {
        $this->fanOutId = $fanOutId ?? Str::uuid7()->toString();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    /** @return list<class-string> */
    public function middleware(): array
    {
        return [SetPermissionsTeamJobMiddleware::class];
    }

    public function handle(NotifyOrganisationUsersService $notifier): void
    {
        $startedAt = hrtime(true);
        $lastUserId = $this->afterUserId;

        while (($userIds = $notifier->candidateIds($this->organisationId, $this->notification, $lastUserId, self::BATCH_SIZE)) !== []) {
            foreach ($notifier->withoutDelivered($this->fanOutId, $userIds) as $notificationId => $userId) {
                $notifier->deliver($this->organisationId, $userId, $this->notification, $notificationId);

                if (hrtime(true) - $startedAt >= self::BUDGET_SECONDS * 1_000_000_000) {
                    self::dispatch($this->organisationId, $this->notification, $this->fanOutId, $userId);

                    return;
                }
            }

            $lastUserId = $userIds[array_key_last($userIds)];
        }
    }
}
