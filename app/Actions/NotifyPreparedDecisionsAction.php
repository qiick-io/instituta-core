<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DecisionNotificationEnum;
use App\Jobs\SendWebPushJob;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Notifications\DecisionsPreparedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\SettingsRepositoryService;
use App\Services\WebPush\WebPushService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Tells the person who must confirm a set that it waits. Call it in the transaction that stores the
 * set, which holds the organisation lock. Nothing is queued before the commit.
 */
final readonly class NotifyPreparedDecisionsAction
{
    /** Across all keys of a person, so an agent cannot wear them down with messages (NIST SP 800-63B-4, 3.1.3). */
    public const int MAX_MESSAGES_PER_HOUR = 6;

    private const int WINDOW_SECONDS = 3600;

    public function __construct(private SettingsRepositoryService $settings, private WebPushService $push, private ActivityEventLoggerService $audit) {}

    public function execute(ReviewDecisionSet $set, User $person): DecisionNotificationEnum
    {
        $phoneIds = WebPushSubscription::query()->useWritePdo()->where('user_id', $person->id)->orderBy('id')->pluck('id')->all();
        $outcome = match (true) {
            ! $this->settings->isPushEnabled() => DecisionNotificationEnum::Off,
            // Before the keys are read: without a phone there is nothing to create them for.
            $phoneIds === [] => DecisionNotificationEnum::NoDevice,
            ! $this->push->isAvailable() => DecisionNotificationEnum::Off,
            ! RateLimiter::attempt('decision-push:'.$person->id, self::MAX_MESSAGES_PER_HOUR, static fn (): bool => true, self::WINDOW_SECONDS) => DecisionNotificationEnum::Limited,
            default => DecisionNotificationEnum::Queued,
        };

        // The set is stored by then: a queue that is down must not turn it into an error.
        DB::afterCommit(static fn () => rescue(static function () use ($set, $person, $outcome, $phoneIds): void {
            foreach ($outcome === DecisionNotificationEnum::Queued ? $phoneIds : [] as $phoneId) {
                SendWebPushJob::dispatch($phoneId, $set->id);
            }
            $person->notify(new DecisionsPreparedNotification($set));
        }));

        $this->audit->log('brain', 'review.decisions_notified', 'review.decisions_notified', $person, null, [
            'organisation_id' => $set->organisation_id,
            'decision_set_id' => $set->id,
            'outcome' => $outcome->value,
        ]);

        return $outcome;
    }
}
