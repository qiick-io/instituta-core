<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebPushEndReasonEnum;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Facades\DB;

/** Stops the notifications of one phone, or of all phones when no phone is named. */
final readonly class EndWebPushSubscriptionsAction
{
    public function __construct(private ActivityEventLoggerService $audit) {}

    public function execute(User $user, WebPushEndReasonEnum $reason, ?string $subscriptionId = null): int
    {
        return DB::transaction(function () use ($user, $reason, $subscriptionId): int {
            $ended = WebPushSubscription::query()->where('user_id', $user->id)
                ->when($subscriptionId !== null, static fn ($phones) => $phones->whereKey($subscriptionId))
                ->delete();

            if ($ended > 0) {
                $this->audit->log('auth', 'web_push.ended', 'Phone notifications ended', $user, null, [
                    'reason' => $reason->value,
                    'count' => $ended,
                    ...($subscriptionId === null ? [] : ['subscription_id' => $subscriptionId]),
                ]);
            }

            return $ended;
        });
    }
}
