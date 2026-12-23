<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\BrainWriteGateService;
use App\Services\ProposalQueryService;
use Illuminate\Support\Facades\Cache;

/**
 * What a connected agent should do unasked (#785): the lesson duties of its product, and how much
 * waits for the person behind the key. Counts only, never a title or text of a pending record.
 */
final readonly class McpAgentBriefingService
{
    public const int MAX_COUNTED = 50;

    private const int DUTIES_CACHE_SECONDS = 300;

    private const int PENDING_CACHE_SECONDS = 60;

    private const string LESSON_DUTY = 'After one of these events, finish the correction, then send instituta_propose once with kind "lesson", that signal, the task record as occurrence_ref and one to three pinned records you read as evidence. Describe the process in neutral words, without names, customer details or secrets. Skip the lesson if there is no readable task record or a limit is reached. A person reviews every lesson.';

    private const string LESSON_ON_REQUEST = 'Propose a lesson with instituta_propose and kind "lesson" only when the person asks for one. Leave signal out. A person reviews every lesson.';

    private const string REVIEW_HINT = 'Tell the person these counts and ask whether to go through them now. Start only after a yes. Use instituta_reviews and instituta_review_prepare if they are listed, instituta_gaps for gaps, or share review_url. The person decides and confirms every item.';

    public function __construct(
        private McpReviewAccessService $access,
        private McpGapReviewService $gaps,
        private ProposalQueryService $proposals,
        private AgentLessonService $lessons,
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
            // Checked on every call: only the counts below are cached.
            $actor = $this->access->actor($key, $perimeter, ApiKeyScopeEnum::BrainReviewRead);
        } catch (ContractException) {
            return null;
        }

        $cacheKey = 'instituta:pending-review:'.hash('sha256', json_encode([
            $key->id, $actor->person->id, $perimeter->toArray(), $actor->personPerimeter->toArray(),
        ], JSON_THROW_ON_ERROR));
        /** @var array{proposals: int, lesson_drafts: int, gaps: int} $counts */
        $counts = Cache::remember($cacheKey, self::PENDING_CACHE_SECONDS, fn (): array => [
            ...$this->countProposals($actor),
            'gaps' => $this->gaps->countOpen($actor, self::MAX_COUNTED),
        ]);

        return array_sum($counts) === 0 ? null : [
            ...$counts,
            'counts_up_to' => self::MAX_COUNTED,
            'review_url' => route('review.proposals.index'),
            'hint' => self::REVIEW_HINT,
        ];
    }

    /**
     * shortcut: like the gaps, counts within the newest entries the key can see. Page further if a
     * key ever sees many more records than its creator.
     *
     * @return array{proposals: int, lesson_drafts: int}
     */
    private function countProposals(McpReviewActorData $actor): array
    {
        $entries = $this->proposals->modelsInPerimeter($actor->keyPerimeter, ProposalStatusEnum::Open, self::MAX_COUNTED);
        $ids = array_values($entries->map(static fn (Proposal $proposal): string => $proposal->id)->all());
        $visible = $ids === [] ? $entries : $this->access->asPerson(
            $actor, fn (PerimeterData $perimeter) => $this->proposals->modelsInPerimeter($perimeter, ProposalStatusEnum::Open, self::MAX_COUNTED, $ids),
        );
        $lessonEntries = $visible->filter(static fn (Proposal $proposal): bool => AgentLessonService::isReservedPath($proposal->path));
        // A removal request holds no draft of its own and stays with the ordinary proposals.
        $drafts = $lessonEntries->isEmpty() ? collect() : AgentLesson::query()->whereIn('proposal_id', $lessonEntries->pluck('id'))->get()->toBase();
        // A draft is as visible as the task record it came from, for the key and for the person.
        $readable = $this->lessons->readable($actor->keyPerimeter, $drafts);
        $readable = $this->access->asPerson($actor, fn (PerimeterData $perimeter) => $this->lessons->readable($perimeter, $readable));

        return ['proposals' => $visible->count() - $drafts->count(), 'lesson_drafts' => $readable->count()];
    }

    private static function dutiesCacheKey(string $productId): string
    {
        return 'instituta:agent-duties:'.$productId;
    }
}
