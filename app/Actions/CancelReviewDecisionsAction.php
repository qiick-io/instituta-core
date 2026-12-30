<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\Organisation;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Facades\DB;

/** Stops an unconfirmed set its person did not ask for. It needs no identity confirmation, because it only stops something. */
final readonly class CancelReviewDecisionsAction
{
    public function __construct(private ActivityEventLoggerService $audit) {}

    public function execute(ReviewDecisionSet $set, User $person): ReviewDecisionSet
    {
        return DB::transaction(function () use ($set, $person): ReviewDecisionSet {
            // Use the same lock order as confirmation and preparation so cancellation cannot be overwritten.
            Organisation::query()->lockForUpdate()->findOrFail($set->organisation_id);
            $locked = ReviewDecisionSet::query()->where('user_id', $person->id)->lockForUpdate()->findOrFail($set->id);
            if (! in_array($locked->currentState(), [ReviewDecisionSetStateEnum::Preparing, ReviewDecisionSetStateEnum::Waiting], true)) {
                return $locked;
            }

            $locked->forceFill(['state' => ReviewDecisionSetStateEnum::Cancelled, 'preparation_position' => null])->save();
            // Discard the private details of cancelled invitations and gap resolutions.
            $locked->entries()->whereNotNull('payload')->reorder()->update(['payload' => null]);
            $this->audit->logDurably('brain', 'review.decisions_cancelled', 'review.decisions_cancelled', $person, [
                'organisation_id' => $locked->organisation_id,
                'decision_set_id' => $locked->id,
                'prepared_by' => $locked->api_key_id,
            ]);

            return $locked;
        });
    }
}
