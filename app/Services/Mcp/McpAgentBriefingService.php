<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonData;
use App\Enums\ApiKeyScopeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\BrainWriteGateService;
use Illuminate\Support\Facades\Cache;

/**
 * What a connected agent should do unasked (#785): the lesson duties of its product, and whether
 * its key can help the person review. The review hint is fixed text: it reads no pending record, so it
 * cannot reveal one.
 */
final readonly class McpAgentBriefingService
{
    private const int DUTIES_CACHE_SECONDS = 300;

    private const string LESSON_DUTY = 'After one of these events, finish the correction, then send instituta_propose once with kind "lesson", that signal, the task record as occurrence_ref and one to three records you read as evidence, each with item.id and item.citation.revision_id from instituta_read with your session. Describe the process in neutral words, without names, customer details or secrets. Skip the lesson if a limit is reached. A person reviews every lesson.';

    private const string LESSON_ON_REQUEST = 'Propose a lesson with instituta_propose and kind "lesson" only when the person asks for one. Leave signal out. A person reviews every lesson.';

    private const string NO_RECORD_FOLDER = 'This key cannot save task records in '.AgentLessonData::TASK_RECORD_PATH.'. Skip the lesson if the task has no record you can read, and tell the person.';

    private const string REVIEW_HINT = 'End your first answer with one question: ask the person whether to go through open proposals, gaps and lesson drafts for review now. You can list them after a yes, with instituta_reviews if it is listed, with instituta_gaps for gaps, or by sharing review_url. This hint is the same whether or not any are open, so do not say that some are. The person decides and confirms every item.';

    public function __construct(
        private McpReviewAccessService $access,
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

        $duties = Cache::remember(self::dutiesCacheKey($perimeter->scopeId), self::DUTIES_CACHE_SECONDS, function () use ($perimeter, $key): array {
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
        if ($duties === []) {
            return $duties;
        }

        // The switches are cached for the product, but the folders belong to this key.
        $duties['how'] .= ' '.($perimeter->allowsLocation(null, AgentLessonData::TASK_RECORD_PATH) ? AgentLessonData::RECORD_HELP : self::NO_RECORD_FOLDER);

        return $duties;
    }

    /** @return array<string, mixed>|null */
    private function pendingReview(PerimeterData $perimeter, ApiKey $key): ?array
    {
        try {
            $this->access->actor($key, $perimeter, ApiKeyScopeEnum::BrainReviewRead);
        } catch (ContractException) {
            return null;
        }

        return ['hint' => self::REVIEW_HINT, 'review_url' => route('review.proposals.index')];
    }

    private static function dutiesCacheKey(string $productId): string
    {
        return 'instituta:agent-duties:'.$productId;
    }
}
