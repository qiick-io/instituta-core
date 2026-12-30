<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\LessonDraftRateLimitedException;
use App\Models\ApiKey;
use Illuminate\Support\Facades\DB;

/** Tracks a key across products. Writes share the organisation lock with intake and settings. */
final readonly class AgentLessonDraftRateService
{
    // At a rate of one per hour, each millisecond earns one credit. Integer credits preserve
    // partial tokens across requests and work identically across the supported databases.
    private const int CREDITS_PER_DRAFT = 3_600_000;

    public function __construct(private AgentLessonSettingsService $settings) {}

    /** @return array{rate_per_hour: int, burst: int, drafts_remaining: int, retry_after_seconds: int, open_drafts: int} */
    public function allowance(string $organisationId, ApiKey $key): array
    {
        [$rate, $burst, $openLimit] = $this->settings->sharedDraftLimits($organisationId);
        $now = now('UTC')->getTimestampMs();
        $row = DB::table('agent_lesson_draft_buckets')->useWritePdo()->where('organisation_id', $organisationId)->where('api_key_id', $key->id)->first();
        $credits = $row === null ? $burst * self::CREDITS_PER_DRAFT
            : $this->refill((int) $row->credits, (int) $row->refilled_at_ms, $now, $rate, $burst);

        return [
            'rate_per_hour' => $rate, 'burst' => $burst, 'drafts_remaining' => intdiv($credits, self::CREDITS_PER_DRAFT),
            'retry_after_seconds' => $this->retryAfter($credits, $rate), 'open_drafts' => $openLimit,
        ];
    }

    /** Debit only in the same transaction as the fresh submission. */
    public function debit(string $organisationId, ApiKey $key): void
    {
        [$rate, $burst] = $this->settings->sharedDraftLimits($organisationId);
        $now = now('UTC')->getTimestampMs();
        $identity = ['organisation_id' => $organisationId, 'api_key_id' => $key->id];
        $bucket = DB::table('agent_lesson_draft_buckets')->where($identity);
        $row = (clone $bucket)->lockForUpdate()->first();
        $last = $row === null ? $now : (int) $row->refilled_at_ms;
        $credits = $row === null ? $burst * self::CREDITS_PER_DRAFT : $this->refill((int) $row->credits, $last, $now, $rate, $burst);
        if ($credits < self::CREDITS_PER_DRAFT) {
            throw new LessonDraftRateLimitedException($this->retryAfter($credits, $rate));
        }

        $values = ['credits' => $credits - self::CREDITS_PER_DRAFT, 'refilled_at_ms' => max($last, $now)];
        if ($row === null) {
            $bucket->insert([...$identity, ...$values]);
        } else {
            $bucket->update($values);
        }
    }

    /** Settle past time at the old rate and apply the new burst immediately, before settings commit. */
    public function settleSettingsChange(string $organisationId, int $oldRate, int $oldBurst, int $newBurst): void
    {
        $now = now('UTC')->getTimestampMs();
        $maximum = min($oldBurst, $newBurst) * self::CREDITS_PER_DRAFT;
        DB::update('UPDATE agent_lesson_draft_buckets
            SET credits = CASE
                WHEN credits + (CASE WHEN refilled_at_ms < ? THEN ? - refilled_at_ms ELSE 0 END) * ? > ? THEN ?
                ELSE credits + (CASE WHEN refilled_at_ms < ? THEN ? - refilled_at_ms ELSE 0 END) * ? END,
                refilled_at_ms = CASE WHEN refilled_at_ms < ? THEN ? ELSE refilled_at_ms END
            WHERE organisation_id = ?', [$now, $now, $oldRate, $maximum, $maximum, $now, $now, $oldRate, $now, $now, $organisationId]);
    }

    private function refill(int $credits, int $last, int $now, int $rate, int $burst): int
    {
        return min($burst * self::CREDITS_PER_DRAFT, $credits + max(0, $now - $last) * $rate);
    }

    private function retryAfter(int $credits, int $rate): int
    {
        return (int) ceil(max(0, self::CREDITS_PER_DRAFT - $credits) / ($rate * 1000));
    }
}
