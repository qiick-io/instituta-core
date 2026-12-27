<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\AgentLessonQueueFiltersData;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewDecisionEnum;
use App\Exceptions\ContractException;
use App\Models\Proposal;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Applies the same ordering and snapshot pagination to each review surface.
 *
 * @phpstan-import-type ReviewCase from AgentLessonReviewCaseService
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 *
 * @phpstan-type QueueEntry array{entry: Proposal, draft: LessonDraft, block: \App\Enums\ReviewBlockEnum|null}
 * @phpstan-type Rank array{case_count: int, signals: list<string>, age_days: int, score: int}
 */
final class AgentLessonQueueService
{
    public const int PREVIEW_CASES = 5;

    private const int CASE_WEIGHT = 4;

    private const int MAX_SCORED_CASES = 10;

    private const int SIGNAL_WEIGHT = 2;

    private const int SNAPSHOT_MINUTES = 5;

    private const int SECONDS_PER_DAY = 86_400;

    /**
     * @param  positive-int  $limit
     * @param  Closure(): array<string, QueueEntry>  $initial  Eligible, readable entries only.
     * @param  Closure(list<string>): array<string, QueueEntry>  $reload  Live checks for only the IDs under this cursor.
     * @return array{entries: array<string, QueueEntry>, ranks: array<string, Rank>, next_cursor: string|null, previous_cursor: string|null, products: array<string, string>}
     */
    public function page(string $reader, AgentLessonQueueFiltersData $filters, ?string $cursor, int $limit, Closure $initial, Closure $reload): array
    {
        $binding = hash('sha256', json_encode([$reader, $filters->values(), $limit], JSON_THROW_ON_ERROR));
        if ($cursor === null) {
            $entries = $initial();
            $now = now('UTC')->getTimestamp();
            $id = (string) Str::uuid7();
            $ranks = [];
            $products = [];
            foreach ($entries as $entryId => $entry) {
                if (! $this->isEligible($entry)) {
                    continue;
                }

                $products[$entry['draft']['lesson']->product_id] = $entry['draft']['text']['product_name'];
                $rank = $this->rank($entry['entry'], $entry['draft']['cases'], $now);
                if ($this->matches($entry, $rank, $filters)) {
                    $ranks[$entryId] = $rank;
                }
            }

            $ids = array_keys($ranks);
            usort($ids, static fn (string $first, string $second): int => [
                -$ranks[$first]['score'], $entries[$first]['entry']->created_at?->getTimestamp(), $first,
            ] <=> [
                -$ranks[$second]['score'], $entries[$second]['entry']->created_at?->getTimestamp(), $second,
            ]);
            $snapshot = ['binding' => $binding, 'ids' => $ids, 'at' => $now];
            if (count($ids) > $limit) {
                Cache::put($this->cacheKey($id), $snapshot, now()->addMinutes(self::SNAPSHOT_MINUTES));
            }
            $position = 0;
        } else {
            [$id, $position] = $this->position($cursor);
            $snapshot = Cache::get($this->cacheKey($id));
            if (! is_array($snapshot) || ($snapshot['binding'] ?? null) !== $binding
                || ! is_array($snapshot['ids'] ?? null) || ! array_is_list($snapshot['ids'])
                || ! array_all($snapshot['ids'], static fn (mixed $id): bool => is_string($id)) || ! is_int($snapshot['at'] ?? null)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The review cursor expired or belongs to different filters. Start the list again.');
            }
            $entries = [];
            $products = [];
        }

        $page = $ranks = [];
        $next = $position;
        // A later page rechecks scope and open state. Receiving a case never moves an ID in this snapshot.
        foreach (array_chunk(array_slice($snapshot['ids'], $position), $limit) as $chunk) {
            $current = $cursor === null ? $entries : $reload($chunk);
            foreach ($chunk as $entryId) {
                $entry = $current[$entryId] ?? null;
                if ($entry !== null && $this->isEligible($entry)) {
                    $rank = $this->rank($entry['entry'], $entry['draft']['cases'], $snapshot['at']);
                    if ($this->matches($entry, $rank, $filters)) {
                        if (count($page) === $limit) {
                            break 2;
                        }
                        $page[$entryId] = $entry;
                        $ranks[$entryId] = $rank;
                    }
                }
                $next++;
            }
        }

        return [
            'entries' => $page, 'ranks' => $ranks, 'products' => $products,
            'next_cursor' => $next < count($snapshot['ids']) ? $this->cursor($id, $next) : null,
            'previous_cursor' => $position > 0 ? $this->cursor($id, max(0, $position - $limit)) : null,
        ];
    }

    /** @param QueueEntry $entry A reviewer may discard a draft whose approval is blocked. */
    private function isEligible(array $entry): bool
    {
        $block = $entry['block'];

        return $block === null || ReviewDecisionSetService::isRejectableDespite($block, ReviewDecisionEnum::Reject);
    }

    /**
     * @param  list<ReviewCase>  $cases
     * @return Rank
     */
    private function rank(Proposal $entry, array $cases, int $at): array
    {
        $signals = array_values(array_unique(array_filter(array_column($cases, 'signal'), is_string(...))));
        sort($signals);
        $age = intdiv(max(0, $at - ($entry->created_at?->getTimestamp() ?? $at)), self::SECONDS_PER_DAY);
        $score = self::CASE_WEIGHT * min(count($cases), self::MAX_SCORED_CASES) + $age
            + (array_intersect([AgentLessonSignalEnum::FailedTest->value, AgentLessonSignalEnum::ReopenedTicket->value], $signals) === [] ? 0 : self::SIGNAL_WEIGHT);

        return ['case_count' => count($cases), 'signals' => $signals, 'age_days' => $age, 'score' => $score];
    }

    /**
     * @param  QueueEntry  $entry
     * @param  Rank  $rank
     */
    private function matches(array $entry, array $rank, AgentLessonQueueFiltersData $filters): bool
    {
        $lesson = $entry['draft']['lesson'];

        return ($filters->productId === null || $lesson->product_id === $filters->productId)
            && ($filters->activityType === null || $lesson->activity_type === $filters->activityType)
            && ($filters->signal === null || in_array($filters->signal, $rank['signals'], true))
            && ($filters->maxAgeDays === null || $rank['age_days'] < $filters->maxAgeDays)
            && ($filters->search === '' || array_any([
                $entry['entry']->path, $entry['draft']['text']['product_name'], $lesson->takeaway, $lesson->situation, $lesson->what_happened,
            ], static fn (string $field): bool => mb_stripos($field, $filters->search) !== false));
    }

    private function cacheKey(string $id): string
    {
        return 'instituta:lesson-queue:'.$id;
    }

    private function cursor(string $id, int $position): string
    {
        return Crypt::encryptString(json_encode([$id, $position], JSON_THROW_ON_ERROR));
    }

    /** @return array{string, int} */
    private function position(string $cursor): array
    {
        try {
            $position = json_decode(Crypt::decryptString($cursor), true);
            if (is_array($position) && is_string($position[0] ?? null) && is_int($position[1] ?? null)) {
                return [$position[0], $position[1]];
            }
        } catch (DecryptException) {
            // Refuse malformed and tampered cursors with the same response.
        }

        throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The review cursor is not valid. Start the list again.');
    }
}
