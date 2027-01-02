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
 * @phpstan-import-type ScoredCase from AgentLessonReviewCaseService
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 *
 * @phpstan-type QueueEntry array{entry: Proposal, draft: LessonDraft|null, block: \App\Enums\ReviewBlockEnum|null}
 * @phpstan-type Rank array{case_count: int, signals: list<string>, age_days: int, score: int}
 */
final class AgentLessonQueueService
{
    public const int PREVIEW_CASES = 5;

    public const int SNAPSHOT_LIMIT = 250;

    private const int CASE_WEIGHT = 4;

    private const int MAX_SCORED_CASES = 10;

    private const int MAX_SCORED_CASES_PER_OPERATOR = 3;

    private const int SIGNAL_WEIGHT = 2;

    private const int SNAPSHOT_MINUTES = 5;

    private const int SECONDS_PER_DAY = 86_400;

    /**
     * @template TEntry of QueueEntry
     *
     * @param  positive-int  $limit
     * @param  Closure(): iterable<string, TEntry>  $initial  Scoped drafts and authorised browser shells.
     * @param  Closure(list<string>): array<string, TEntry>  $reload  Live checks for only the IDs under this cursor.
     * @return array{entries: array<string, TEntry>, ranks: array<string, Rank>, next_cursor: string|null, previous_cursor: string|null, products: array<string, string>, available: int, total: int}
     */
    public function page(string $reader, AgentLessonQueueFiltersData $filters, ?string $cursor, int $limit, Closure $initial, Closure $reload): array
    {
        $binding = hash('sha256', json_encode([$reader, $filters->values()], JSON_THROW_ON_ERROR));
        if ($cursor === null) {
            $now = now('UTC')->getTimestamp();
            $id = (string) Str::uuid7();
            $ranks = [];
            $products = [];
            $total = 0;
            foreach ($initial() as $entryId => $entry) {
                if (! $this->isEligible($entry)) {
                    continue;
                }

                $draft = $entry['draft'];
                if ($draft !== null && count($products) < self::SNAPSHOT_LIMIT) {
                    $products[$draft['lesson']->product_id] = $draft['text']['product_name'];
                }

                $rank = $draft === null ? null : $this->rank($entry['entry'], $draft['cases'], $now);
                if (! $this->matches($entry, $rank, $filters, $now)) {
                    continue;
                }

                $total++;
                $ranks[$entryId] = [$rank === null, -($rank['score'] ?? 0), $entry['entry']->created_at?->getTimestamp(), $entryId];
                if (count($ranks) >= self::SNAPSHOT_LIMIT * 2) {
                    uasort($ranks, static fn (array $first, array $second): int => $first <=> $second);
                    $ranks = array_slice($ranks, 0, self::SNAPSHOT_LIMIT, preserve_keys: true);
                }
            }

            uasort($ranks, static fn (array $first, array $second): int => $first <=> $second);
            $ids = array_slice(array_keys($ranks), 0, self::SNAPSHOT_LIMIT);
            $snapshot = ['binding' => $binding, 'ids' => $ids, 'at' => $now, 'total' => $total];
            if (count($ids) > $limit) {
                Cache::put($this->cacheKey($id), $snapshot, now()->addMinutes(self::SNAPSHOT_MINUTES));
            }
            $position = 0;
        } else {
            [$id, $position] = $this->position($cursor);
            $snapshot = Cache::get($this->cacheKey($id));
            if (! is_array($snapshot) || ($snapshot['binding'] ?? null) !== $binding
                || ! is_array($snapshot['ids'] ?? null) || ! array_is_list($snapshot['ids'])
                || ! array_all($snapshot['ids'], static fn (mixed $id): bool => is_string($id)) || ! is_int($snapshot['at'] ?? null)
                || ! is_int($snapshot['total'] ?? null)) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The review cursor expired or belongs to different filters. Start the list again.');
            }
            $products = [];
        }

        $page = $ranks = [];
        $next = $position;
        // A later page rechecks scope and open state. Receiving a case never moves an ID in this snapshot.
        foreach (array_chunk(array_slice($snapshot['ids'], $position), $limit) as $chunk) {
            $current = $reload($chunk);
            foreach ($chunk as $entryId) {
                $entry = $current[$entryId] ?? null;
                if ($entry !== null && $this->isEligible($entry)) {
                    $draft = $entry['draft'];
                    $rank = $draft === null ? null : $this->rank($entry['entry'], $draft['cases'], $snapshot['at']);
                    if ($this->matches($entry, $rank, $filters, $snapshot['at'])) {
                        if (count($page) === $limit) {
                            break 2;
                        }
                        $page[$entryId] = $entry;
                        if ($rank !== null) {
                            $ranks[$entryId] = $rank;
                        }
                    }
                }
                $next++;
            }
        }

        return [
            'entries' => $page, 'ranks' => $ranks, 'products' => $products,
            'available' => count($snapshot['ids']),
            'total' => $snapshot['total'],
            'next_cursor' => $next < count($snapshot['ids']) ? $this->cursor($id, $next) : null,
            'previous_cursor' => $position > 0 ? $this->cursor($id, max(0, $position - $limit)) : null,
        ];
    }

    /** @param QueueEntry $entry A reviewer may discard a draft whose approval is blocked. */
    private function isEligible(array $entry): bool
    {
        $block = $entry['block'];

        return $entry['draft'] === null || $block === null || ReviewDecisionSetService::isRejectableDespite($block, ReviewDecisionEnum::Reject);
    }

    /**
     * @param  list<ScoredCase>  $cases
     * @return Rank
     */
    private function rank(Proposal $entry, array $cases, int $at): array
    {
        $signals = array_values(array_unique(array_filter(array_column($cases, 'signal'), is_string(...))));
        sort($signals);
        $age = $this->ageDays($entry, $at);
        $byOperator = [];
        foreach ($cases as $case) {
            // Unattributed cases share one cap so missing attribution cannot boost the score.
            $operator = $case['operator_key'] ?? '';
            $byOperator[$operator] = min(($byOperator[$operator] ?? 0) + 1, self::MAX_SCORED_CASES_PER_OPERATOR);
        }
        $score = self::CASE_WEIGHT * min(array_sum($byOperator), self::MAX_SCORED_CASES) + $age
            + (array_intersect([AgentLessonSignalEnum::FailedTest->value, AgentLessonSignalEnum::ReopenedTicket->value], $signals) === [] ? 0 : self::SIGNAL_WEIGHT);

        return ['case_count' => count($cases), 'signals' => $signals, 'age_days' => $age, 'score' => $score];
    }

    /**
     * @param  QueueEntry  $entry
     * @param  Rank|null  $rank
     */
    private function matches(array $entry, ?array $rank, AgentLessonQueueFiltersData $filters, int $at): bool
    {
        $proposal = $entry['entry'];
        $draft = $entry['draft'];
        $age = $rank['age_days'] ?? $this->ageDays($proposal, $at);
        if (($filters->productId !== null && $proposal->product_id !== $filters->productId)
            || ($filters->maxAgeDays !== null && $age >= $filters->maxAgeDays)) {
            return false;
        }
        if ($draft === null) {
            // The browser shell links to single-draft review. Filters must never match its hidden text or cases.
            return $filters->activityType === null && $filters->signal === null
                && ($filters->search === '' || mb_stripos($proposal->path, $filters->search) !== false);
        }

        $lesson = $draft['lesson'];

        return ($filters->activityType === null || $lesson->activity_type === $filters->activityType)
            && ($filters->signal === null || in_array($filters->signal, $rank['signals'] ?? [], true))
            && ($filters->search === '' || array_any([
                $proposal->path, $draft['text']['product_name'], $lesson->takeaway, $lesson->situation, $lesson->what_happened,
            ], static fn (string $field): bool => mb_stripos($field, $filters->search) !== false));
    }

    private function ageDays(Proposal $entry, int $at): int
    {
        return intdiv(max(0, $at - ($entry->created_at?->getTimestamp() ?? $at)), self::SECONDS_PER_DAY);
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
