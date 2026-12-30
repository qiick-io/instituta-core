<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AdminChangeKindEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Clears private details as soon as a prepared change can no longer be confirmed (#812). */
final readonly class ForgetAdminChangeDetailsAction
{
    private const int BATCH_SIZE = 100;

    /** Sets that were confirmed, became outdated or expired. */
    public function execute(): int
    {
        $forgotten = 0;
        $cutoff = now();
        $this->expirePreparations($cutoff);

        // Discover candidates without locking review sets or entries. A set cannot reopen or extend its deadline.
        ReviewDecisionEntry::query()->useWritePdo()->select('id')->whereNotNull('payload')
            ->whereIn('review_decision_set_id', $this->settled($cutoff))
            ->chunkById(self::BATCH_SIZE, function (Collection $entries) use (&$forgotten, $cutoff): void {
                $entryIds = array_values($entries->map(static fn (ReviewDecisionEntry $entry): string => $entry->id)->all());
                $forgotten += $this->forgetBatch($entryIds, $cutoff);
            });

        return $forgotten;
    }

    /** Close expired preparations while holding the same set lock as the validation worker. */
    private function expirePreparations(\DateTimeInterface $cutoff): void
    {
        $expired = ReviewDecisionSet::query()->useWritePdo()->where('state', ReviewDecisionSetStateEnum::Preparing)
            ->where('expires_at', '<=', $cutoff)->select('id');
        $connection = $expired->getModel()->getConnection();
        $expired->chunkById(self::BATCH_SIZE, static function (Collection $sets) use ($expired, $connection): void {
            $connection->transaction(static function () use ($expired, $sets, $connection): void {
                $candidates = (clone $expired)->whereKey($sets->modelKeys());
                $lock = in_array($connection->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true) ? 'for update skip locked' : true;
                $ids = (clone $candidates)->reorder('id')->lock($lock)->pluck('id')->all();
                if ($ids !== []) {
                    $candidates->whereKey($ids)->update(['state' => ReviewDecisionSetStateEnum::Stale, 'preparation_position' => null]);
                }
            });
        });
    }

    /** @param list<string> $entryIds */
    private function forgetBatch(array $entryIds, \DateTimeInterface $cutoff): int
    {
        $entries = ReviewDecisionEntry::query()->whereKey($entryIds)->whereNotNull('payload')
            ->whereIn('review_decision_set_id', $this->settled($cutoff));
        $connection = $entries->getModel()->getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $entries->update(['payload' => null]);
        }

        return $connection->transaction(static function () use ($entries): int {
            // A confirmation or erasure may still hold an entry. The next sweep will try it again.
            $availableIds = $entries->forceIndex('PRIMARY')->lock('for update skip locked')->pluck('id')->all();
            if ($availableIds === []) {
                return 0;
            }

            return (clone $entries)->whereKey($availableIds)->update(['payload' => null]);
        });
    }

    /** @return Builder<ReviewDecisionSet> */
    private function settled(\DateTimeInterface $cutoff): Builder
    {
        return ReviewDecisionSet::query()->select('id')
            ->whereIn('state', [ReviewDecisionSetStateEnum::Confirmed, ReviewDecisionSetStateEnum::Stale, ReviewDecisionSetStateEnum::Cancelled])
            ->orWhere(static fn (Builder $waiting) => $waiting->where('state', ReviewDecisionSetStateEnum::Waiting)->where('expires_at', '<=', $cutoff));
    }

    /** An erased address leaves every set that still waits. Without this entry such a set cannot be confirmed. */
    public function forgetEmail(#[\SensitiveParameter] string $email): void
    {
        ReviewDecisionEntry::query()->where('kind', AdminChangeKindEnum::InviteUser)->whereNotNull('payload')->lazyById()
            ->filter(static fn (ReviewDecisionEntry $entry): bool => ($entry->payload['email'] ?? null) === mb_strtolower($email))
            ->each(static fn (ReviewDecisionEntry $entry) => $entry->delete());
    }
}
