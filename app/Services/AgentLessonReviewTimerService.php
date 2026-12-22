<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\AgentLessonReviewTimeData;
use Illuminate\Contracts\Session\Session;

/**
 * Times a lesson review from the opened page to the decision, in the reviewer's own session.
 * Only the duration leaves it. Open tabs restart at each decision, so no minute counts twice.
 */
final class AgentLessonReviewTimerService
{
    // A page left open this long measures a break, not a review.
    public const int MAX_SECONDS = 3600;

    private const string SESSION_KEY = 'agent_lesson_reviews';

    public function start(Session $session, string $proposalId, bool $isGrouped): void
    {
        $reviews = $this->live($session);
        $reviews[$proposalId] = ['started_at' => $reviews[$proposalId]['started_at'] ?? now()->getTimestamp(), 'is_grouped' => $isGrouped];
        $session->put(self::SESSION_KEY, $reviews);
    }

    /** @param list<string> $similarProposalIds */
    public function measure(Session $session, string $proposalId, array $similarProposalIds): AgentLessonReviewTimeData
    {
        $review = $this->live($session)[$proposalId] ?? null;

        return new AgentLessonReviewTimeData(
            $review === null ? null : now()->getTimestamp() - $review['started_at'],
            $review['is_grouped'] ?? false,
            $similarProposalIds,
        );
    }

    public function finish(Session $session, string $proposalId): void
    {
        $reviews = $this->live($session);
        unset($reviews[$proposalId]);
        $session->put(self::SESSION_KEY, array_map(
            static fn (array $review): array => [...$review, 'started_at' => now()->getTimestamp()], $reviews,
        ));
    }

    /** @return array<string, array{started_at: int, is_grouped: bool}> */
    private function live(Session $session): array
    {
        /** @var array<string, array{started_at: int, is_grouped: bool}> $reviews */
        $reviews = $session->get(self::SESSION_KEY, []);

        return array_filter($reviews, static fn (array $review): bool => now()->getTimestamp() - $review['started_at'] <= self::MAX_SECONDS);
    }
}
