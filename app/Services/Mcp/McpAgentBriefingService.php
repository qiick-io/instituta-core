<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\BrainWriteGateService;
use Illuminate\Support\Facades\Cache;

/**
 * What a connected agent should do unasked (#785): the lesson duties of its product, and how much
 * waits for the person behind the key. Counts only, never a title or text of a pending record.
 */
final readonly class McpAgentBriefingService
{
    private const int DUTIES_CACHE_SECONDS = 300;

    private const string LESSON_DUTY = 'After one of these events, finish the correction, then send instituta_propose once with kind "lesson", that signal, the task record as occurrence_ref and one to three pinned records you read as evidence. Describe the process in neutral words, without names, customer details or secrets. Skip the lesson if there is no readable task record or a limit is reached. A person reviews every lesson.';

    private const string LESSON_ON_REQUEST = 'Propose a lesson with instituta_propose and kind "lesson" only when the person asks for one. Leave signal out. A person reviews every lesson.';

    private const string REVIEW_HINT = 'Tell the person these counts and ask whether to go through them now. Start only after a yes. Use instituta_reviews and instituta_review_prepare if they are listed, instituta_gaps for gaps, or share review_url. The person decides and confirms every item.';

    public function __construct(
        private McpReviewAccessService $access,
        private McpPendingReviewService $pending,
        private AgentLessonSettingsService $lessonSettings,
        private BrainWriteGateService $writeGate,
    ) {}

    public static function forgetDuties(string $productId): void
    {
        Cache::forget(self::dutiesCacheKey($productId));
    }

    /**
     * The extra blocks for the first context answer of a task. A failure here never costs the
     * agent its context.
     *
     * @return array{agent_duties?: array<string, mixed>, pending_review?: array<string, mixed>}
     */
    public function forTask(PerimeterData $perimeter, ApiKey $key): array
    {
        return array_filter([
            'agent_duties' => rescue(fn (): ?array => $this->duties($perimeter, $key)),
            'pending_review' => rescue(fn (): ?array => $this->pendingReview($perimeter, $key)),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function duties(PerimeterData $perimeter, ApiKey $key): ?array
    {
        // The same conditions the lesson intake applies: an exact product key that can write there.
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $key->organisation_id === null
            || ! $perimeter->allowsLocation(null, AgentLessonService::PATH_PREFIX)
            || $this->writeGate->refusal($key, $perimeter, 'mcp') !== null) {
            return null;
        }

        return Cache::remember(self::dutiesCacheKey($perimeter->scopeId), self::DUTIES_CACHE_SECONDS, function () use ($perimeter, $key): array {
            $settings = $this->lessonSettings->forProduct((string) $key->organisation_id, $perimeter->scopeId);
            if (! $settings->isCaptureEnabled) {
                return [];
            }

            $signals = $settings->enabledSignals();

            return [
                'propose_lesson_after' => $signals,
                'how' => $signals === [] ? self::LESSON_ON_REQUEST : self::LESSON_DUTY,
                'limits' => [
                    'drafts_per_day' => $settings->dailyDraftLimit,
                    'open_drafts' => AgentLessonDraftIntakeService::MAX_OPEN_PER_SUBMITTER,
                ],
            ];
        });
    }

    /** @return array<string, mixed>|null */
    private function pendingReview(PerimeterData $perimeter, ApiKey $key): ?array
    {
        try {
            // Nothing here is cached: a change of access or visibility shows on the next call.
            $actor = $this->access->actor($key, $perimeter, ApiKeyScopeEnum::BrainReviewRead);
        } catch (ContractException) {
            return null;
        }

        $counts = $this->pending->counts($actor);

        return array_sum($counts) === 0 ? null : [
            ...array_map(static fn (int $count): string => $count > McpPendingReviewService::MAX_EXACT ? McpPendingReviewService::MAX_EXACT.'+' : (string) $count, $counts),
            'review_url' => route('review.proposals.index'),
            'hint' => self::REVIEW_HINT,
        ];
    }

    private static function dutiesCacheKey(string $productId): string
    {
        return 'instituta:agent-duties:'.$productId;
    }
}
