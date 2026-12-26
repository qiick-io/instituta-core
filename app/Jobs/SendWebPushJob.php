<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\EndWebPushSubscriptionsAction;
use App\Enums\WebPushEndReasonEnum;
use App\Enums\WebPushResultEnum;
use App\Models\WebPushSubscription;
use App\Services\WebPush\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends a test message to one phone. It carries only the ID, so a failed job shows nothing about the phone. */
final class SendWebPushJob implements ShouldQueue
{
    use Queueable;

    private const int TEST_LIFETIME_SECONDS = 300;

    private const array RETRY_SECONDS = [10, 60];

    public int $tries = 3;

    public function __construct(public readonly string $subscriptionId)
    {
        $this->afterCommit();
    }

    public function handle(WebPushService $push, EndWebPushSubscriptionsAction $end): void
    {
        $phone = WebPushSubscription::query()->useWritePdo()->with('user')->find($this->subscriptionId);
        if ($phone === null || $phone->user === null || ! $phone->user->is_active || ! $push->isAvailable()) {
            return;
        }

        $locale = $phone->user->locale;
        $result = $push->send($phone, [
            'title' => __('Notifications work on this phone', locale: $locale),
            'body' => __('Tap to open your notification settings.', locale: $locale),
        ], self::TEST_LIFETIME_SECONDS);

        if ($result === WebPushResultEnum::Sent) {
            $phone->forceFill(['last_success_at' => now()])->save();
        } elseif ($result === WebPushResultEnum::Gone) {
            $end->execute($phone->user, WebPushEndReasonEnum::Gone, $phone->id);
        } elseif ($result === WebPushResultEnum::Retry && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_SECONDS[$this->attempts() - 1] ?? 60);
        }
    }
}
