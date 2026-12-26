<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\WebPushSubscriptionData;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Notifications\PhoneNotificationsChangedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\WebPush\WebPushService;
use Illuminate\Support\Facades\DB;

/** Registers a phone after its owner confirmed their identity. A browser belongs to the last account that registered it. */
final readonly class RegisterWebPushSubscriptionAction
{
    public function __construct(private ActivityEventLoggerService $audit) {}

    public function execute(User $user, #[\SensitiveParameter] WebPushSubscriptionData $data): WebPushSubscription
    {
        return DB::transaction(function () use ($user, $data): WebPushSubscription {
            $hash = WebPushService::endpointHash($data->endpoint);
            $previous = WebPushSubscription::query()->with('user')->where('endpoint_hash', $hash)->lockForUpdate()->first();
            // A new row, never a changed owner: a message already queued for the old one finds nothing.
            $previous?->delete();

            $phone = (new WebPushSubscription)->forceFill([
                'user_id' => $user->id,
                'endpoint' => $data->endpoint,
                'p256dh' => $data->p256dh,
                'auth' => $data->auth,
                'endpoint_hash' => $hash,
                'label' => $data->label,
            ]);
            $phone->save();

            $previousOwner = $previous?->user;
            if ($previous !== null && $previousOwner instanceof User && ! $previousOwner->is($user)) {
                $this->audit->log('auth', 'web_push.moved', 'Phone notifications moved to another account', $previousOwner, null, ['subscription_id' => $previous->id]);
                $previousOwner->notify(new PhoneNotificationsChangedNotification($previous->label, isAdded: false));
            }

            $this->audit->log('auth', 'web_push.registered', 'Phone registered for notifications', $user, $user, ['subscription_id' => $phone->id]);
            $user->notify(new PhoneNotificationsChangedNotification($phone->label, isAdded: true));

            return $phone;
        });
    }
}
