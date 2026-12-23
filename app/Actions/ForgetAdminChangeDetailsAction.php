<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AdminChangeKindEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use Illuminate\Database\Eloquent\Builder;

/** Removes what a prepared admin change says about people as soon as nobody can confirm it any more (#812). */
final readonly class ForgetAdminChangeDetailsAction
{
    /** Sets that were confirmed, became outdated or expired. */
    public function execute(): int
    {
        return ReviewDecisionEntry::query()->whereNotNull('payload')
            ->whereIn('review_decision_set_id', ReviewDecisionSet::query()->select('id')->where(static fn (Builder $closed) => $closed
                ->where('state', '!=', ReviewDecisionSetStateEnum::Waiting)->orWhere('expires_at', '<=', now())))
            ->update(['payload' => null]);
    }

    /** An erased address leaves every set that still waits. Without this entry such a set cannot be confirmed. */
    public function forgetEmail(#[\SensitiveParameter] string $email): void
    {
        ReviewDecisionEntry::query()->where('kind', AdminChangeKindEnum::InviteUser)->whereNotNull('payload')->lazyById()
            ->filter(static fn (ReviewDecisionEntry $entry): bool => ($entry->payload['email'] ?? null) === mb_strtolower($email))
            ->each(static fn (ReviewDecisionEntry $entry) => $entry->delete());
    }
}
