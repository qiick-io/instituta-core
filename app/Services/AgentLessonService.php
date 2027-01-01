<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\EmbedAgentLessonAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\AgentLessonData;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Jobs\EmbedAgentLessonJob;
use App\Models\Activity;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Mcp\McpCredentialGuidanceService;
use App\Services\StepUp\InstitutaStepUpService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owns the reserved native lesson location, exact product pilot and reviewed payload.
 *
 * @phpstan-import-type ScoredCase from AgentLessonReviewCaseService
 */
final readonly class AgentLessonService
{
    public const string PATH_PREFIX = 'agent-lessons/';

    public const string ANCHOR = 'lesson';

    public const string TITLE = 'Agent lesson';

    public const string SHELL = '# Lesson';

    public const string GROUP = 'agent_lessons';

    public const string CAPTURE_ENABLED = 'is_agent_lesson_capture_enabled';

    public const string RECALL_ENABLED = 'is_agent_lesson_recall_enabled';

    public const string DRAFT_RATE_PER_HOUR = 'agent_lesson_draft_rate_per_hour';

    public const int DEFAULT_DRAFT_RATE_PER_HOUR = 30;

    public const int MAX_DRAFT_RATE_PER_HOUR = 120;

    public const string DRAFT_BURST = 'agent_lesson_draft_burst';

    public const int DEFAULT_DRAFT_BURST = 10;

    public const int MAX_DRAFT_BURST = 30;

    public const string OPEN_DRAFT_LIMIT = 'agent_lesson_open_draft_limit';

    public const int DEFAULT_OPEN_DRAFT_LIMIT = 5;

    public const int MAX_OPEN_DRAFT_LIMIT = 50;

    public const string CAPTURE_OFF = 'Lesson proposals are off for this product. A product owner can turn on "Let agents propose lessons" in Settings → Agent lessons. Until then skip the lesson and tell the person.';

    public function __construct(
        private ProposalContentScreeningService $screening,
        private AgentLessonEvidenceService $evidence,
    ) {}

    public static function isReservedPath(string $path): bool
    {
        return str_starts_with(strtolower($path), self::PATH_PREFIX);
    }

    public static function path(string $id): string
    {
        return self::PATH_PREFIX.$id.'.md';
    }

    /**
     * The product a lesson or its task record belongs to, as a perimeter. A broader credential names a
     * product it covers. An unknown product and one it does not cover get the same answer.
     */
    public function withinProduct(PerimeterData $perimeter, mixed $productId): PerimeterData
    {
        $productId = is_string($productId) ? strtolower($productId) : $productId;
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            if ($productId !== null && $productId !== $perimeter->scopeId) {
                throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'This connection covers only its own product. Send product_id '.$perimeter->scopeId.' or leave it out.');
            }

            return $perimeter;
        }

        $this->assertLessonFolder($perimeter);
        $product = is_string($productId) ? app(PerimeterScopeColumnsService::class)->withinProduct($perimeter, $productId) : null;
        if ($product === null) {
            $help = app(McpCredentialGuidanceService::class)->lessonProduct($perimeter);
            throw $productId === null
                ? new ContractException(ContractErrorCodeEnum::ValidationFailed, 'product_id is missing. '.$help)
                : new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'This connection does not cover that product_id. '.$help);
        }

        return $product;
    }

    public function assertCaptureScope(PerimeterData $perimeter, Source $source, AgentLessonData $data): void
    {
        $this->assertLessonFolder($perimeter);
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $perimeter->scopeId !== $data->productId) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'A lesson belongs to the product it is submitted in.');
        }

        $this->assertPilot($source, $data->productId);
    }

    /** Checked before the payload, so an agent does not look for evidence it could never submit. */
    public function assertLessonFolder(PerimeterData $perimeter): void
    {
        $problem = $this->folderProblem($perimeter);
        if ($problem !== null) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, $problem);
        }
    }

    public function folderProblem(PerimeterData $perimeter): ?string
    {
        return $perimeter->allowsLocation(null, self::PATH_PREFIX) ? null
            : 'This connection is limited to folders or areas that exclude lessons. Ask the person for a key whose folders include agent-lessons and the task records.';
    }

    /** Why a credential that may propose cannot propose a lesson in this product, or null when it can. */
    public function captureProblem(PerimeterData $product): ?string
    {
        $organisationId = (string) app(PerimeterScopeColumnsService::class)->columnsFor($product)[0];

        return $this->folderProblem($product)
            ?? ($product->scopeType === ScopeTypeEnum::Product && $this->isEnabled($organisationId, $product->scopeId, self::CAPTURE_ENABLED) ? null : self::CAPTURE_OFF);
    }

    /** Match a removal to the precise published lesson, never a draft or an unrelated item. */
    public function forRevision(string $organisationId, string $sourceId, string $stableKey, ?string $revisionId): ?AgentLesson
    {
        if ($revisionId === null || ! Str::isUuid($stableKey)) {
            return null;
        }

        return AgentLesson::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('source_id', $sourceId)->where('native_revision_id', $revisionId)->whereNotNull('item_id')->find($stableKey);
    }

    public function forProposal(Proposal $proposal): ?AgentLesson
    {
        return AgentLesson::query()->useWritePdo()->where('proposal_id', $proposal->id)
            ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)->first();
    }

    public function screen(#[\SensitiveParameter] AgentLessonData $data): void
    {
        $fields = [$data->situation, $data->whatHappened, $data->takeaway];
        $this->screening->assertSafe($fields);
        $this->screening->assertNoInlineCredentials($fields);
    }

    /** Apply current screening to prose approved on an earlier version. */
    public function isSafeForRecall(AgentLesson $lesson): bool
    {
        return isset($this->safeRecallIds([$lesson])[$lesson->id]);
    }

    /**
     * Screen candidates from one read snapshot together. Delivery still rechecks the live denylist.
     *
     * @param  list<AgentLesson>  $lessons
     * @return array<string, true>
     */
    public function safeRecallIds(array $lessons): array
    {
        $textById = [];
        foreach ($lessons as $lesson) {
            $fields = [$lesson->situation, $lesson->what_happened, $lesson->takeaway];
            try {
                foreach ($fields as $field) {
                    if (AgentLessonData::plainText($field) !== $field) {
                        continue 2;
                    }
                }
            } catch (ContractException) {
                continue;
            }
            $textById[$lesson->id] = $fields;
        }

        return array_map(static fn (): true => true, array_diff_key($textById, $this->screening->shortTextRefusals($textById)));
    }

    /**
     * A lesson drafted from a task record is visible only to those who may read that record now.
     * Without the record nobody can be checked, so the lesson is withheld.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @return Collection<int, AgentLesson>
     */
    public function readable(PerimeterData $perimeter, Collection $lessons): Collection
    {
        $drafted = $lessons->whereNotNull('draft_signal')->pluck('id');
        $origins = $drafted->isEmpty() ? collect() : DB::table('agent_lesson_occurrences')->useWritePdo()
            ->whereIn('lesson_id', $drafted)->where('is_origin', true)->pluck('task_item_id', 'lesson_id');
        $items = $origins->isEmpty() ? collect() : Item::query()->withinPerimeter($perimeter)
            ->whereIn('items.id', $origins->unique()->values())->pluck('items.id')->flip();

        return $lessons->filter(fn (AgentLesson $lesson): bool => $lesson->draft_signal === null || $items->has($origins->get($lesson->id, '')))->values();
    }

    public function isReadable(PerimeterData $perimeter, AgentLesson $lesson): bool
    {
        return $this->readable($perimeter, new Collection([$lesson]))->isNotEmpty();
    }

    /** The task record was deleted, so the text can only be discarded. */
    public function isOriginGone(AgentLesson $lesson): bool
    {
        return $lesson->draft_signal !== null
            && ! DB::table('agent_lesson_occurrences')->useWritePdo()->where('lesson_id', $lesson->id)->where('is_origin', true)->exists();
    }

    /**
     * @param  list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null  $evidence  Already read for this perimeter.
     * @param  list<ScoredCase>|null  $cases  Already filtered for this perimeter.
     * @return array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null, review_hash?: string}
     */
    public function review(AgentLesson $lesson, PerimeterData $perimeter, ?string $policy = null, ?array $evidence = null, ?array $cases = null): array
    {
        $fields = [
            'activity_type' => $lesson->activity_type,
            'outcome_kind' => $lesson->outcome_kind,
            'situation' => $lesson->situation,
            'what_happened' => $lesson->what_happened,
            'takeaway' => $lesson->takeaway,
            'scope' => $lesson->scope,
            'expires_at' => $lesson->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'evidence' => $evidence ?? $this->evidence->readable($lesson->evidence ?? [], $lesson->organisation_id, $perimeter),
        ];
        $policy ??= $this->policyFingerprints($lesson)[0] ?? null;
        if ($fields['evidence'] === null || $policy === null) {
            return $fields;
        }

        $binding = [
            $lesson->id, $lesson->proposal_id, $lesson->organisation_id, $lesson->product_id, $lesson->source_id,
            $lesson->native_revision_id, $lesson->approval_fingerprint, $policy, $this->reviewFields($fields),
        ];
        if ($lesson->approved_at === null || $lesson->suspended_at !== null) {
            $binding[] = AgentLessonReviewCaseService::forPreview($cases ?? $this->visibleReviewCases($lesson, $perimeter));
        }
        if ($lesson->suspended_at !== null) {
            $binding[] = $lesson->native_revision_id;
            $binding[] = $lesson->suspended_at->getTimestamp();
            // The audit row distinguishes suspensions committed in the same second.
            $binding[] = Activity::query()->useWritePdo()->where('organisation_id', $lesson->organisation_id)
                ->where('subject_type', (new Proposal)->getMorphClass())->where('subject_id', $lesson->proposal_id)
                ->where('event', 'lesson.recall_suspended')->latest('id')->value('public_id');
        }

        return [...$fields, 'review_hash' => $this->fingerprint($binding, $this->signingKeys()[0])];
    }

    /** Recheck the approved bytes and their binding under the publication transaction's locks. */
    public function forPublication(Proposal $proposal, Source $source, ?string $reviewerId, ?string $reviewHash, ?PerimeterData $perimeter, bool $isConfirmedReview = false): ?AgentLesson
    {
        if (! self::isReservedPath($proposal->path)) {
            return null;
        }

        $hasHumanConfirmation = $isConfirmedReview || app(InstitutaStepUpService::class)->allowsBrowserSession(request());
        if ($proposal->action === ProposalActionEnum::Delete && $proposal->path === self::path($proposal->stable_key) && $proposal->batch_id === null
            && $proposal->status === ProposalStatusEnum::Open && $reviewerId !== null
            && $hasHumanConfirmation) {
            $lesson = $this->forRevision($proposal->organisation_id, $source->id, $proposal->stable_key, $proposal->base_revision_id);
            if ($lesson !== null) {
                return $lesson;
            }
        }

        $lesson = $this->forProposal($proposal);
        if ($lesson === null || $reviewerId === null || $reviewHash === null || $perimeter === null
            || ! $hasHumanConfirmation || $proposal->status !== ProposalStatusEnum::Open
            || $proposal->canonical_proposal_id !== null
            || $proposal->action !== ProposalActionEnum::Create || $proposal->batch_id !== null
            || $proposal->scope_type !== ScopeTypeEnum::Product || $proposal->scope_id !== $lesson->product_id
            || $proposal->product_id !== $lesson->product_id || $proposal->stable_key !== $lesson->id
            || $proposal->path !== self::path($lesson->id) || $proposal->body !== self::SHELL
            || $proposal->title !== self::TITLE || $proposal->frontmatter_changes !== null
            || $lesson->item_id !== null || $lesson->native_revision_id !== null) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Publishing a lesson requires explicit web review of its draft.');
        }

        $this->assertPilot($source, $lesson->product_id);

        return $lesson;
    }

    /** Publication and re-approval both validate the exact displayed bytes under the write lock. */
    public function assertReviewedContent(AgentLesson $lesson, ?string $reviewHash, PerimeterData $perimeter, ?bool $isRemovingCheck, ?string $note): string
    {
        $policy = $this->policyFingerprints($lesson)[0] ?? null;
        $cases = $this->visibleReviewCases($lesson, $perimeter);
        $review = $this->review($lesson, $perimeter, $policy, cases: $cases);
        if ($policy === null || $reviewHash === null || ! isset($review['review_hash']) || ! hash_equals($review['review_hash'], $reviewHash)) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The lesson changed. Reload the review before approving it.');
        }
        if ($isRemovingCheck === null || ($isRemovingCheck && trim($note ?? '') === '')) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'State whether the lesson removes a check or step. Explain any removal in the decision note.');
        }
        $this->screening->assertSafe([$note]);
        $this->screening->assertNoInlineCredentials([(string) $note]);

        $data = AgentLessonData::fromInput(['kind' => 'lesson', ...$this->reviewFields($review)]);
        if ($data->productId !== $lesson->product_id || $data->situation !== $lesson->situation
            || $data->whatHappened !== $lesson->what_happened || $data->takeaway !== $lesson->takeaway) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The stored lesson is no longer valid.');
        }
        if (AgentLessonIndexService::isEnabled() && $lesson->approved_at === null && ! AgentLessonData::hasConcreteSituation($data->situation)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The situation must describe a concrete condition that tells the reviewer when this lesson applies.');
        }
        $data->assertLiveExpiry();
        $this->screen($data);

        return $policy;
    }

    /** Persist the seal in the same transaction as the reviewed revision. */
    public function recordApproval(AgentLesson $lesson, string $reviewerId, string $reviewedPolicy, ?string $note, PerimeterData $perimeter): void
    {
        $cases = $this->visibleReviewCases($lesson, $perimeter);
        $digest = $this->caseEvidenceDigest($cases);
        if ($digest !== null || $lesson->getRawOriginal('approval_case_digest') !== null) {
            app(AgentLessonReviewCaseService::class)->markApprovalEvidence($lesson->id, array_column(
                array_filter($cases, static fn (array $case): bool => $case['evidence'] !== null), 'task_item_id',
            ));
        }
        $lesson->forceFill([
            'approved_by_principal_id' => $reviewerId, 'approved_at' => now('UTC'), 'approval_reason' => $note,
            'approval_case_digest' => $digest,
        ]);
        $lesson->forceFill(['approval_fingerprint' => $this->approvalFingerprint($lesson, $reviewedPolicy, $this->signingKeys()[0])])->save();

        if (EmbedAgentLessonAction::isEnabled() && $lesson->native_revision_id !== null) {
            $job = (new EmbedAgentLessonJob($lesson->id, $lesson->native_revision_id))->beforeCommit();
            DB::afterCommit(static fn () => rescue(static fn () => Bus::dispatch($job)));
        }
    }

    /** @param list<string> $policies */
    public function hasLiveApproval(AgentLesson $lesson, array $policies): bool
    {
        return $this->matchesApproval($lesson, $policies)
            && Principal::query()->useWritePdo()->active()->whereKey($lesson->approved_by_principal_id)
                ->where('type', Principal::HUMAN_TYPE)->whereHas('user', fn ($query) => $query->where('is_active', true))->exists();
    }

    /**
     * Verify the same approval seals in a batch for metadata recall. Lessons with the same
     * policy dependencies share a query, and every approver must still be active.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array<string, string|null>  $coveringRules
     * @return Collection<int, AgentLesson>
     */
    public function withLiveApprovals(Collection $lessons, array $coveringRules): Collection
    {
        $active = Principal::query()->useWritePdo()->active()->whereKey($lessons->pluck('approved_by_principal_id')->filter()->unique()->values()->all())
            ->where('type', Principal::HUMAN_TYPE)->whereHas('user', fn ($query) => $query->where('is_active', true))->pluck('id')->flip();
        $lessons = $lessons->filter(static fn (AgentLesson $lesson): bool => $lesson->approved_by_principal_id !== null && $active->has($lesson->approved_by_principal_id));
        $policies = $this->batchedPolicyFingerprints($lessons, $coveringRules);

        return $lessons->filter(fn (AgentLesson $lesson): bool => $this->matchesApproval($lesson, $policies[$lesson->id] ?? []));
    }

    /** @param list<string> $policies */
    private function matchesApproval(AgentLesson $lesson, array $policies): bool
    {
        if ($lesson->approval_fingerprint === null || $lesson->approved_at === null || $lesson->approved_by_principal_id === null) {
            return false;
        }

        foreach ($this->signingKeys() as $index => $key) {
            if (isset($policies[$index]) && hash_equals($lesson->approval_fingerprint, $this->approvalFingerprint($lesson, $policies[$index], $key))) {
                return true;
            }
        }

        return false;
    }

    /** Closed at all, or with a reader: closed for them. Nothing can resume a closed lesson. */
    public function isEnded(AgentLesson $lesson, ?PerimeterData $reader = null): bool
    {
        $ending = $this->ending($lesson);

        return $ending !== null && ($reader === null || $this->endsFor($ending, $reader));
    }

    public function ending(AgentLesson $lesson): ?\stdClass
    {
        return DB::table('agent_lesson_endings')->useWritePdo()->where('lesson_id', $lesson->id)->first();
    }

    /**
     * A person who closes a lesson closes it for everyone. A synced rule takes over only from readers who can
     * read it, so nobody is left without both. Once that rule is gone or inactive, the lesson stays closed.
     */
    public function endsFor(\stdClass $ending, PerimeterData $reader): bool
    {
        return ! self::isClosedBySync($ending)
            || ! Item::query()->useWritePdo()->whereKey($ending->reference_item_id)->where('status', ItemStatusEnum::Active->value)->exists()
            || Item::query()->withinPerimeter($reader)->whereKey($ending->reference_item_id)->exists();
    }

    /** A manual promotion always stores the better result that a person verified. A sync has none to store. */
    public static function isClosedBySync(\stdClass $ending): bool
    {
        return $ending->ending === AgentLessonEndingEnum::PromotedToRule->value && $ending->improvement === null;
    }

    /**
     * The evidence of each lesson that this reader can see in full, by lesson ID.
     *
     * @param  Collection<int, AgentLesson>  $lessons  Lessons of one organisation.
     * @return array<string, list<array{item_id: string, revision_id: string, anchor?: string, title: string}>>
     */
    public function readableEvidence(PerimeterData $perimeter, Collection $lessons): array
    {
        return $lessons->isEmpty() ? [] : array_filter($this->evidence->readableSets(
            $lessons->mapWithKeys(static fn (AgentLesson $lesson): array => [$lesson->id => $lesson->evidence ?? []])->all(), $lessons->firstOrFail()->organisation_id, $perimeter,
        ), static fn (?array $records): bool => $records !== null);
    }

    public function hasReadableEvidence(AgentLesson $lesson, PerimeterData $perimeter): bool
    {
        return $this->withReadableEvidence($perimeter, new Collection([$lesson]))->isNotEmpty();
    }

    /**
     * Both the lesson's own pins and its sealed approval cases must still match live evidence.
     *
     * @param  Collection<int, AgentLesson>  $lessons  Lessons of one organisation.
     * @return Collection<int, AgentLesson>
     */
    public function withReadableEvidence(PerimeterData $perimeter, Collection $lessons): Collection
    {
        $evidence = $this->readableEvidence($perimeter, $lessons);
        $readable = $lessons->filter(static fn (AgentLesson $lesson): bool => isset($evidence[$lesson->id]));

        return $this->withValidApprovalCases($readable);
    }

    /**
     * @param  Collection<int, AgentLesson>  $lessons
     * @return Collection<int, AgentLesson>
     */
    public function withValidApprovalCases(Collection $lessons): Collection
    {
        $sealed = $lessons->filter(static fn (AgentLesson $lesson): bool => $lesson->getRawOriginal('approval_case_digest') !== null);
        $validCases = app(AgentLessonReviewCaseService::class)->validApprovalCases($sealed);

        return $lessons->filter(function (AgentLesson $lesson) use ($validCases): bool {
            $approvedCases = $lesson->getRawOriginal('approval_case_digest');

            return $approvedCases === null || $approvedCases === $this->caseEvidenceDigest($validCases[$lesson->id] ?? []);
        });
    }

    /** @return list<ScoredCase> */
    private function visibleReviewCases(AgentLesson $lesson, PerimeterData $perimeter): array
    {
        return app(AgentLessonReviewCaseService::class)->visible($perimeter, collect([$lesson]))[$lesson->id] ?? [];
    }

    /**
     * The seal binds case evidence without retaining another copy of the task record references.
     *
     * @param  list<array<string, mixed>>  $cases
     */
    private function caseEvidenceDigest(array $cases): ?string
    {
        $pinned = [];
        foreach ($cases as $case) {
            if ($case['evidence'] === null) {
                continue;
            }

            $pinned[$case['task_item_id']] = array_map(static fn (array $pin): array => array_diff_key($pin, ['title' => true]), $case['evidence']);
        }
        ksort($pinned);

        return $pinned === [] ? null : hash('sha256', json_encode($pinned, JSON_THROW_ON_ERROR));
    }

    /**
     * The rules and decisions an approval depends on: those the lesson cites, others on the same topic, and
     * those in the areas of its records. A change to one of them asks for a new review, even if it is absent
     * from the pack. Other rules of the product leave the approval in place.
     *
     * @param  string|null  $coveringRuleId  The new rule that closed the lesson for its readers. Its arrival must
     *                                       not end the approval for the others, who never see it.
     * @return list<string>
     */
    public function policyFingerprints(AgentLesson $lesson, ?string $coveringRuleId = null): array
    {
        $cited = Item::query()->useWritePdo()->where('organisation_id', $lesson->organisation_id)
            ->whereIn('id', array_column($lesson->evidence ?? [], 'item_id'))->toBase()->get(['id', 'area', 'resolution_key']);

        return $this->signRelatedPolicies($lesson, $cited->pluck('id')->all(), $cited->pluck('area')->filter()->unique()->all(), $cited->pluck('resolution_key')->filter()->unique()->all(), $coveringRuleId);
    }

    /**
     * Load evidence locations together and reuse the signed policy for drafts with the same
     * dependencies in this read. Only policy items among the cited IDs affect the policy query.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @return array<string, string>
     */
    public function reviewPolicies(Collection $lessons): array
    {
        return array_map(static fn (array $policies): string => $policies[0], $this->batchedPolicyFingerprints($lessons, []));
    }

    /**
     * @param  Collection<int, AgentLesson>  $lessons
     * @param  array<string, string|null>  $coveringRules
     * @return array<string, non-empty-list<string>>
     */
    private function batchedPolicyFingerprints(Collection $lessons, array $coveringRules): array
    {
        if ($lessons->count() <= 1) {
            $lesson = $lessons->first();
            $fingerprints = $lesson === null ? [] : $this->policyFingerprints($lesson, $coveringRules[$lesson->id] ?? null);

            return $lesson === null || $fingerprints === [] ? [] : [$lesson->id => $fingerprints];
        }

        $fingerprints = [];
        foreach ($lessons->groupBy('organisation_id') as $organisationId => $organisationLessons) {
            $evidenceIds = $organisationLessons->flatMap(static fn (AgentLesson $lesson): array => array_column($lesson->evidence ?? [], 'item_id'))->unique()->all();
            $items = Item::query()->useWritePdo()->where('organisation_id', $organisationId)->whereKey($evidenceIds);
            $cited = (clone $items)->toBase()->get(['id', 'area', 'resolution_key'])->keyBy('id');
            ProductPolicyScopeService::policies($items);
            $policyIds = $items->where('trust_level', TrustLevelEnum::Authoritative)->where('status', ItemStatusEnum::Active)->pluck('id')->flip();
            $signed = [];

            foreach ($organisationLessons as $lesson) {
                $evidence = $cited->only(array_column($lesson->evidence ?? [], 'item_id'));
                $ids = $evidence->intersectByKeys($policyIds)->keys()->sort()->values()->all();
                $areas = $evidence->pluck('area')->filter()->unique()->sort()->values()->all();
                $keys = $evidence->pluck('resolution_key')->filter()->unique()->sort()->values()->all();
                $coveringRule = $coveringRules[$lesson->id] ?? null;
                $selector = serialize([$lesson->product_id, $ids, $areas, $keys, $coveringRule]);
                $signed[$selector] ??= $this->signRelatedPolicies($lesson, $ids, $areas, $keys, $coveringRule);
                if ($signed[$selector] !== []) {
                    $fingerprints[$lesson->id] = $signed[$selector];
                }
            }
        }

        return $fingerprints;
    }

    /**
     * @param  array<array-key, string>  $ids
     * @param  array<array-key, string>  $areas
     * @param  array<array-key, string>  $keys
     * @return list<string>
     */
    private function signRelatedPolicies(AgentLesson $lesson, array $ids, array $areas, array $keys, ?string $coveringRuleId = null): array
    {
        return $this->signPolicies($lesson, static fn (Builder $policies): Builder => $policies->when($coveringRuleId !== null, static fn (Builder $others) => $others->where('items.id', '<>', $coveringRuleId))->where(fn (Builder $related) => $related
            ->whereIn('items.id', $ids)
            ->orWhereIn('items.area', $areas)
            ->orWhereIn('items.resolution_key', $keys)));
    }

    /**
     * Approvals once depended on every rule of the product. Sign one that is still valid on those terms again,
     * so that it survives the upgrade. One that is not valid keeps asking for a review.
     * shortcut: only the upgrade migration calls this, remove both once the first stable release folds the migrations.
     */
    public function rebindApproval(AgentLesson $lesson): void
    {
        $policy = $this->policyFingerprints($lesson)[0] ?? null;
        if ($policy !== null && $this->matchesApproval($lesson, $this->signPolicies($lesson))) {
            $lesson->forceFill(['approval_fingerprint' => $this->approvalFingerprint($lesson, $policy, $this->signingKeys()[0])])->save();
        }
    }

    /**
     * @param  (Closure(Builder<Item>): Builder<Item>)|null  $narrow
     * @return list<string>
     */
    private function signPolicies(AgentLesson $lesson, ?Closure $narrow = null): array
    {
        $product = Product::query()->useWritePdo()->find($lesson->product_id);
        if ($product === null) {
            return [];
        }

        $policies = Item::query()->useWritePdo()->where('items.organisation_id', $lesson->organisation_id)
            ->where('items.status', ItemStatusEnum::Active->value)
            ->where(fn ($query) => $query->where('items.product_id', $product->id)
                ->orWhere(fn ($parents) => $parents->whereNull('items.product_id')
                    ->where(fn ($company) => $company->whereNull('items.company_id')->orWhere('items.company_id', $product->company_id))));
        ProductPolicyScopeService::policies($policies);
        ProductPolicyScopeService::matchProduct($policies, $product);
        if ($narrow !== null) {
            $narrow($policies);
        }
        // Approvals sign the stored text. MySQL formats JSON its own way, so there the query removes the key.
        $isMysql = $policies->getModel()->getConnection()->getDriverName() === 'mysql';
        $rows = $policies->join('sources', 'sources.id', '=', 'items.source_id')
            ->where('items.trust_level', TrustLevelEnum::Authoritative->value)
            ->orderBy('items.id')
            ->toBase()->get([
                'items.id', 'items.revision_generation', 'items.content_hash', 'items.visibility',
                $isMysql ? DB::raw("JSON_REMOVE(items.frontmatter, '$.".Item::TAGS_KEY."') as frontmatter") : 'items.frontmatter',
                'items.severity', 'items.effective_date', 'items.applies_to', 'sources.trust_level as source_trust', 'sources.maximum_trust_level',
                'sources.default_visibility', 'sources.scope_rewrite_id',
            ])
            ->each(static function (object $row): void {
                $row->frontmatter = Item::authoredFrontmatter($row->frontmatter);
            });

        return array_map(fn (string $key): string => $this->fingerprint($rows->all(), $key), $this->signingKeys());
    }

    private function approvalFingerprint(AgentLesson $lesson, string $policy, #[\SensitiveParameter] string $key): string
    {
        $binding = [
            $lesson->id, $lesson->proposal_id, $lesson->organisation_id, $lesson->product_id, $lesson->source_id,
            $lesson->item_id, $lesson->native_revision_id, $lesson->approved_by_principal_id, $lesson->approved_at?->getTimestamp(),
            $lesson->scope, $lesson->activity_type, $lesson->outcome_kind, $lesson->situation, $lesson->what_happened,
            $lesson->takeaway, $lesson->evidence, $lesson->expires_at->getTimestamp(), $policy,
        ];
        // Retain the signing format for approvals from before case pins were stored.
        $caseDigest = $lesson->getAttributes()['approval_case_digest'] ?? null;
        if ($caseDigest !== null) {
            $binding[] = $caseDigest;
        }

        return $this->fingerprint($binding, $key);
    }

    /** @return non-empty-list<string> */
    public function signingKeys(): array
    {
        return [config()->string('app.key'), ...array_values(array_filter(config()->array('app.previous_keys'), is_string(...)))];
    }

    /**
     * @param  array{evidence: list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null, review_hash?: string}  $review
     * @return array<string, mixed>
     */
    private function reviewFields(array $review): array
    {
        unset($review['review_hash']);
        if ($review['evidence'] !== null) {
            $review['evidence'] = array_map(static fn (array $record): array => array_diff_key($record, ['title' => true]), $review['evidence']);
        }

        return $review;
    }

    /** @param array<mixed> $values */
    private function fingerprint(array $values, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), $key);
    }

    /** Use the primary so an opt-out takes effect on the next request. */
    public function isEnabled(string $organisationId, string $productId, string $key): bool
    {
        return app(AgentLessonSettingsService::class)->isEnabled($organisationId, $productId, $key);
    }

    private function assertPilot(Source $source, string $productId): void
    {
        if ($source->provider !== SourceProviderEnum::Native || $source->product_id !== $productId
            || $source->scope_type !== ScopeTypeEnum::Product || $source->scope_rewrite_id !== null
            || ! $this->isEnabled($source->organisation_id, $productId, self::CAPTURE_ENABLED)) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, self::CAPTURE_OFF);
        }
    }
}
