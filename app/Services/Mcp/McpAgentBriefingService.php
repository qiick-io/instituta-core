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
use App\Services\AgentLessonTaskRecordService;
use App\Services\BrainWriteGateService;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Support\Facades\Cache;

/**
 * What a connected agent should do unasked (#785): the lesson duties of its product, and whether
 * its key can help the person review. The review hint is fixed text: it reads no pending record, so it
 * cannot reveal one.
 */
final readonly class McpAgentBriefingService
{
    private const int DUTIES_CACHE_SECONDS = 300;

    private const string LESSON_DUTY = 'After one of these events, finish the correction, then send instituta_propose once with kind "lesson", that signal, the task record as occurrence_ref, expires_at as a UTC timestamp with whole seconds and a trailing Z, a YYYY-MM-DD date or a day count such as 30d, and one to three records as evidence, each with the item_id and revision_id of an applied receipt or the item.id and item.citation.revision_id of an instituta_read with your session. Describe the process in neutral words, without names, customer details or secrets. Skip the lesson if a limit is reached. A person reviews every lesson.';

    private const string LESSON_OUTCOME = 'When a lesson from this session applied to the task, report it once with instituta_feedback kind lesson_outcome and this session: helped, applied, not_helped, repeated or new_mistake. occurrence_ref is optional.';

    private const string LESSON_ON_REQUEST = 'Propose a lesson with instituta_propose and kind "lesson" only when the person asks for one. Leave signal out. A lesson requires expires_at. A person reviews every lesson.';

    private const string LESSON_LIMIT_REACHED = 'Do not propose a lesson or save a task record for one in this task.';

    private const string LESSON_NEEDS_PRODUCT = 'This connection covers more than one product, and a lesson belongs to one. When the task is about a product in instituta://me, call instituta_context with its product_id and without session: the answer brings its approved lessons and lists its lesson duties.';

    private const string LESSON_PRODUCT = 'Send product_id %s with the lesson, with its task record and when you report a lesson outcome.';

    private const string REVIEW_HINT = 'Ask whether to review proposals, gaps and lesson drafts. After a yes, use instituta_reviews and instituta_review_prepare if listed, or share review_url. The person confirms each item.';

    public function __construct(
        private McpReviewAccessService $access,
        private AgentLessonSettingsService $lessonSettings,
        private BrainWriteGateService $writeGate,
        private AgentLessonTaskRecordService $records,
        private AgentLessonDraftIntakeService $drafts,
        private PerimeterScopeColumnsService $scopes,
    ) {}

    public static function forgetDuties(string $productId): void
    {
        Cache::forget(self::dutiesCacheKey($productId));
    }

    /**
     * The extra blocks for the first context answer of a task. A failure here never costs the
     * agent its context.
     *
     * @param  string|null  $productId  The product the call selected, or the only one its task names.
     * @return array{agent_duties?: array<string, mixed>, pending_review?: array<string, mixed>}
     */
    public function forTask(PerimeterData $perimeter, ApiKey $key, ?string $productId, bool $shouldIncludeGuide, bool $isTaskStart): array
    {
        return array_filter([
            'agent_duties' => rescue(fn (): ?array => $this->duties($perimeter, $key, $productId, $shouldIncludeGuide)),
            'pending_review' => $isTaskStart ? rescue(fn (): ?array => $this->pendingReview($perimeter, $key)) : null,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function duties(PerimeterData $perimeter, ApiKey $key, ?string $productId, bool $shouldIncludeGuide): ?array
    {
        // The same conditions the lesson intake applies: a key that can write lessons in the product.
        if ($key->organisation_id === null || ! $perimeter->allowsLocation(null, AgentLessonService::PATH_PREFIX)
            || $this->writeGate->refusal($key, $perimeter, 'mcp') !== null) {
            return null;
        }
        $isBroad = $perimeter->scopeType !== ScopeTypeEnum::Product;
        if ($isBroad) {
            if ($productId === null) {
                return ['propose_lesson_after' => [], 'how' => self::LESSON_NEEDS_PRODUCT];
            }
            $perimeter = $this->scopes->withinProduct($perimeter, strtolower($productId));
            if ($perimeter === null) {
                return null;
            }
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
            ];
        });
        if ($duties === []) {
            return $duties;
        }

        // A draft over the limit is refused, so tell the agent before it saves a record for it.
        $capacity = $this->drafts->capacity($perimeter->principalId, $key, $key->organisation_id, $perimeter->scopeId);
        $problem = $capacity['problem'];
        unset($capacity['problem']);
        $duties['limits'] = $capacity;
        if ($problem !== null) {
            return [...$duties, 'propose_lesson_after' => [], 'how' => $problem.' '.self::LESSON_LIMIT_REACHED];
        }

        // The switches are cached for the product, but what can be saved depends on this key.
        $instructions = $duties['how'];
        if (! $shouldIncludeGuide && $duties['propose_lesson_after'] !== []) {
            $instructions = 'After a listed signal, finish the correction and propose one lesson. Cite the task record and pinned evidence, and supply expires_at.';
        }
        $productHelp = $isBroad ? ' '.sprintf(self::LESSON_PRODUCT, $perimeter->scopeId) : '';
        $duties['how'] = $instructions.$productHelp.($shouldIncludeGuide
            ? ' '.self::LESSON_OUTCOME.' '.$this->records->saveHelp($perimeter)
            : ' Report outcomes with instituta_feedback. A task record in a Direct scope is published without review. Get the guide with session and include_agent_guide before saving one.');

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
