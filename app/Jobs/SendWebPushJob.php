<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\EndWebPushSubscriptionsAction;
use App\Enums\WebPushEndReasonEnum;
use App\Enums\WebPushResultEnum;
use App\Models\ReviewDecisionSet;
use App\Models\WebPushSubscription;
use App\Services\WebPush\DecisionMessageService;
use App\Services\WebPush\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one message to one phone: about a decision set, or a test. It carries only IDs, so a failed job shows nothing else. */
final class SendWebPushJob implements ShouldQueue
{
    use Queueable;

    private const int TEST_LIFETIME_SECONDS = 300;

    private const array RETRY_SECONDS = [10, 60];

    public int $tries = 3;

    public function __construct(public readonly string $subscriptionId, public readonly ?string $decisionSetId = null)
    {
        $this->afterCommit();
    }

    public function handle(WebPushService $push, DecisionMessageService $decisions, EndWebPushSubscriptionsAction $end): void
    {
        $phone = WebPushSubscription::query()->useWritePdo()->with('user')->find($this->subscriptionId);
        if ($phone === null || $phone->user === null || ! $phone->user->is_active || ! $push->isAvailable()) {
            return;
        }

        $locale = $phone->user->locale;
        $message = [
            'title' => __('Notifications work on this phone', locale: $locale),
            'body' => __('Tap to open your notification settings.', locale: $locale),
        ];
        $lifetime = self::TEST_LIFETIME_SECONDS;

        if ($this->decisionSetId !== null) {
            $set = ReviewDecisionSet::query()->useWritePdo()->find($this->decisionSetId);
            if ($set === null || $set->user_id !== $phone->user_id || ! $set->isWaiting()) {
                return;
            }

            $message = $decisions->for($set, $locale);
            // An undelivered message ends with the set.
            $lifetime = max(1, (int) now()->diffInSeconds($set->expires_at));
        }

        $result = $push->send($phone, $message, $lifetime);

        if ($result === WebPushResultEnum::Sent) {
            $phone->forceFill(['last_success_at' => now()])->save();
        } elseif ($result === WebPushResultEnum::Gone) {
            $end->execute($phone->user, WebPushEndReasonEnum::Gone, $phone->id);
        } elseif ($result === WebPushResultEnum::Retry && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_SECONDS[$this->attempts() - 1] ?? 60);
        }
    }
}
