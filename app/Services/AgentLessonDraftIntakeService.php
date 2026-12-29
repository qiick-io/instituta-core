<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\AgentLessonData;
use App\Data\AgentLessonSignalData;
use App\Data\IdempotencyKeyData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\AgentLessonRecallStatusEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Admits lesson drafts, from a signal or without one. Every method runs under the
 * organisation lock of the submission, so counts and duplicates hold under concurrent calls.
 */
final readonly class AgentLessonDraftIntakeService
{
    public const int MAX_OCCURRENCES = 100;

    public const int MAX_PUBLISHED_FOLLOW_UPS = 25;

    /** The case result of a submission counted as a repeat of an approved lesson. */
    public const string REPEAT_COUNTED = 'repeat_counted';

    public const string JOINED_DRAFT = 'joined_draft';

    public const string JOINED_PUBLISHED = 'joined_published';

    // shortcut: compare the newest active lessons in this activity, add an indexed term lookup if the product outgrows this.
    private const int MAX_NEAR_CANDIDATES = 250;

    public function __construct(
        private AgentLessonService $lessons,
        private NativePublishingPolicyService $publishing,
        private AgentLessonCaseService $cases,
        private AgentLessonDraftRateService $rate,
    ) {}

    public function assertEnabled(Source $source, AgentLessonData $lesson, AgentLessonSignalData $signal): void
    {
        if (! $this->lessons->isEnabled($source->organisation_id, $lesson->productId, $signal->signal->settingKey())) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Lesson drafts from this signal are off for the product. A product owner can turn the event on in Settings → Agent lessons. Skip the lesson. Send it without signal and occurrence_ref only if the person asks for it. The draft limits apply either way.');
        }
    }

    /**
     * The task record the caller cites, resolved like any other read of theirs. Its item ID is the
     * identity every worker shares, whichever reference each one sent. Only a caller that proposes a
     * lesson is told about saving a missing record.
     */
    public function taskItemId(PerimeterData $perimeter, string $reference, bool $isProposing = false): string
    {
        $task = app(ItemReferenceService::class)->named($perimeter, $reference)->first();
        if ($task === null || AgentLessonService::isReservedPath($task->path)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'occurrence_ref is not a task record in your perimeter. Send the item ID, URI, stable key or path of an Instituta record you can read. A pull request, ticket or CI link is not one.'
                .($isProposing ? rtrim(' '.app(AgentLessonTaskRecordService::class)->help($perimeter)) : ''));
        }

        return $task->id;
    }

    /**
     * Prefer exact matches, then attach supporting cases to lessons with equivalent advice and a
     * closely matching report. Cases keep their own pins and never replace the lesson text.
     */
    public function countDuplicate(PerimeterData $perimeter, ApiKey $key, Source $source, AgentLessonData $lesson, string $taskItemId, AgentLessonSignalData $signal, ?IdempotencyKeyData $binding): ?Proposal
    {
        $published = $this->publishedMatch($perimeter, $source, $lesson, $taskItemId);
        $proposal = $published === null
            ? $this->candidate($perimeter, $source, $lesson->productId, self::contentSignature($lesson), $lesson->fields(), $taskItemId)
            : Proposal::query()->useWritePdo()->visibleIn($perimeter, [$published->proposal_id])->first();
        $isNear = $proposal === null;
        if ($isNear) {
            $published = null;
            $near = $this->nearMatches($source, $lesson);
            $proposal = $this->draftProposal($perimeter, $near->whereNull('item_id'), $taskItemId);
            if ($proposal === null) {
                [$proposal, $published] = $this->publishedFollowUp($perimeter, $near->whereNotNull('item_id'), $taskItemId);
            }
        }
        if ($proposal === null) {
            return null;
        }

        $this->publishing->author($this->asSubmittedBy($proposal, $perimeter, $key), $source, null, $key);
        if (app(AgentLessonEvidenceService::class)->readable($lesson->evidence, $source->organisation_id, $perimeter) === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A pinned record is missing, outdated or not readable with this connection. '.AgentLessonData::EVIDENCE_HELP);
        }
        $result = $published !== null && ! $isNear
            ? $this->recordRepeat($published, $taskItemId, $key, $signal)
            : $this->recordOccurrence($proposal->stable_key, $taskItemId, $key, $signal, $lesson->evidence, isFollowUp: $published !== null);
        if ($isNear && $result === 'added') {
            $result = $published === null ? self::JOINED_DRAFT : self::JOINED_PUBLISHED;
        }
        if ($binding !== null) {
            DB::table('agent_lesson_submissions')->insert([
                'proposal_id' => $proposal->id, 'api_key_id' => $key->id, 'created_at' => now('UTC'),
                'idempotency_key' => $binding->key, 'idempotency_fingerprint' => $binding->fingerprint,
                'case_result' => $result,
            ]);
        }

        return $proposal->forceFill(['lesson_case_result' => $result]);
    }

    /**
     * The approved, open lesson about a mistake whose screened text is exactly the submitted one. A new
     * task with it is a repeat after approval: counted on the lesson, whose text and approval stay as they are.
     */
    private function publishedMatch(PerimeterData $perimeter, Source $source, AgentLessonData $lesson, string $taskItemId): ?AgentLesson
    {
        $fields = $lesson->fields();
        // Only a saved task record is counted unseen. Any other reference opens a draft that a person can count as a repeat.
        $task = Item::query()->useWritePdo()->find($taskItemId, ['id', 'path']);
        if ($fields['outcome_kind'] !== 'mistake' || $task === null || ! AgentLessonTaskRecordService::isTaskRecordPath($task->path)) {
            return null;
        }
        $matches = AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $lesson->productId)->where('source_id', $source->id)
            ->where('content_signature', self::contentSignature($lesson))->where('expires_at', '>', now('UTC'))->whereNull('suspended_at')
            ->whereNotNull('item_id')->whereNotNull('approved_at')->orderBy('approved_at')->get()
            ->filter(static fn (AgentLesson $published): bool => $published->activity_type === $fields['activity_type']
                && $published->outcome_kind === $fields['outcome_kind'] && $published->situation === $fields['situation']
                && $published->what_happened === $fields['what_happened'] && $published->takeaway === $fields['takeaway']
                && $published->scope === $fields['scope']);
        foreach ($matches as $match) {
            if ($this->hasLiveApproval($perimeter, $match)) {
                return $match;
            }
        }

        return null;
    }

    /** @return Collection<int, AgentLesson> */
    private function nearMatches(Source $source, AgentLessonData $lesson): Collection
    {
        $text = app(TextSimilarityService::class);

        return AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $lesson->productId)->where('source_id', $source->id)
            ->where('activity_type', $lesson->activityType)->where('outcome_kind', $lesson->outcomeKind)
            ->where('expires_at', '>', now('UTC'))->whereNull('suspended_at')
            ->whereNotIn('id', DB::table('agent_lesson_endings')->select('lesson_id'))
            ->whereExists(Proposal::query()->reviewEntries()->whereColumn('proposals.id', 'agent_lessons.proposal_id')
                ->whereIn('status', [ProposalStatusEnum::Open, ProposalStatusEnum::Accepted])->select('id'))
            ->latest('id')->limit(self::MAX_NEAR_CANDIDATES)->get()
            ->filter(fn (AgentLesson $match): bool => $match->scope === ['product_id' => $lesson->productId]
                && rtrim($match->takeaway, '.!') === rtrim($lesson->takeaway, '.!')
                && $this->hasSimilarReport($text, $match->situation, $lesson->situation)
                && $this->hasSimilarReport($text, $match->what_happened, $lesson->whatHappened));
    }

    /** Keep polarity, decisive verbs, numbers and their order when assessing a paraphrase. */
    private function hasSimilarReport(TextSimilarityService $text, string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }

        $decisive = '/\b(?:n[oó]|not|never|without|fail\w*|pass\w*|didn|doesn|don|can|cannot|must|mustn|omitt?\w*|\d+)\b/iu';
        preg_match_all($decisive, $text->normalise($first), $firstTerms);
        preg_match_all($decisive, $text->normalise($second), $secondTerms);
        $firstWords = $text->words($first);
        $secondWords = $text->words($second);

        return $firstTerms[0] === $secondTerms[0]
            && $text->sharedWords($firstWords, $secondWords) === $text->sharedWords($secondWords, $firstWords)
            && $text->overlap($firstWords, $secondWords) >= TextSimilarityService::MIN_OVERLAP;
    }

    /**
     * Attach near matches to an approved lesson as evidence. A lexical match cannot declare a repeat.
     *
     * @param  Collection<int, AgentLesson>  $matches
     * @return array{?Proposal, ?AgentLesson}
     */
    private function publishedFollowUp(PerimeterData $perimeter, Collection $matches, string $taskItemId): array
    {
        if ($matches->isEmpty()) {
            return [null, null];
        }

        $task = Item::query()->withinPerimeter($perimeter)->find($taskItemId);
        if ($task === null || ! AgentLessonTaskRecordService::isTaskRecordPath($task->path) || $task->personal_data_consent_id !== null) {
            return [null, null];
        }

        $entries = Proposal::query()->useWritePdo()->visibleIn($perimeter, array_values($matches->pluck('proposal_id')->all()))
            ->where('status', ProposalStatusEnum::Accepted)->get()->keyBy('id');
        foreach ($matches->sortBy('approved_at') as $match) {
            $proposal = $entries->get($match->proposal_id);
            if ($proposal !== null && $this->hasLiveApproval($perimeter, $match)) {
                return [$proposal, $match];
            }
        }

        return [null, null];
    }

    private function hasLiveApproval(PerimeterData $perimeter, AgentLesson $lesson): bool
    {
        // A changed rule or revision sends the lesson back to review.
        $status = app(AgentLessonRecallService::class)->status($lesson, $perimeter);

        return in_array($status, [AgentLessonRecallStatusEnum::Available, AgentLessonRecallStatusEnum::Disabled], true)
            && $this->cases->published($perimeter, $lesson->product_id, $lesson->id) !== null;
    }

    /** The server knows only whether the lesson reached the session, not whether it came before the mistake. */
    private function recordRepeat(AgentLesson $published, string $taskItemId, ApiKey $key, AgentLessonSignalData $signal): string
    {
        if (DB::table('agent_lesson_outcomes')->where('lesson_id', $published->id)->count() >= AgentLessonCaseService::MAX_OUTCOMES) {
            return 'at_capacity';
        }
        $isKnownMiss = $signal->session !== null && ! $this->cases->wasDelivered($published->id, $signal->session);
        $isNew = $this->cases->record(
            $published->id, $taskItemId, AgentLessonOutcomeEnum::Repeated,
            $isKnownMiss ? AgentLessonDeliveryStateEnum::NotDelivered : AgentLessonDeliveryStateEnum::Unknown,
            $key->created_by, $signal->session,
        );

        return $isNew ? self::REPEAT_COUNTED : 'already_recorded';
    }

    /**
     * @param  array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}}  $fields
     */
    public function candidate(PerimeterData $perimeter, Source $source, string $productId, string $signature, array $fields, string $taskItemId, ?Proposal $before = null): ?Proposal
    {
        $matches = AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $productId)->where('source_id', $source->id)
            ->where('content_signature', $signature)->where('expires_at', '>', now('UTC'))->whereNull('item_id')->get()
            ->filter(static fn (AgentLesson $draft): bool => $draft->activity_type === $fields['activity_type']
                && $draft->outcome_kind === $fields['outcome_kind'] && $draft->situation === $fields['situation']
                && $draft->what_happened === $fields['what_happened'] && $draft->takeaway === $fields['takeaway']
                && $draft->scope === $fields['scope']);

        return $this->draftProposal($perimeter, $matches, $taskItemId, $before);
    }

    /** @param Collection<int, AgentLesson> $matches */
    private function draftProposal(PerimeterData $perimeter, Collection $matches, string $taskItemId, ?Proposal $before = null): ?Proposal
    {
        if ($matches->isEmpty()) {
            return null;
        }

        $matches = $this->lessons->readable($perimeter, $matches);
        $evidence = $this->lessons->readableEvidence($perimeter, $matches);
        $origins = DB::table('agent_lesson_occurrences')->useWritePdo()
            ->whereIn('lesson_id', $matches->pluck('id'))->where('is_origin', true)->pluck('task_item_id', 'lesson_id')->all();
        $tasks = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', array_unique([$taskItemId, ...array_values($origins)]))->get()->keyBy('id');
        $incoming = $tasks->get($taskItemId);
        $matches = $matches->filter(fn (AgentLesson $draft): bool => isset($evidence[$draft->id])
            && $this->hasEquivalentAudience($tasks->get($origins[$draft->id] ?? ''), $incoming));
        if ($matches->isEmpty()) {
            return null;
        }

        $proposals = Proposal::query()->useWritePdo()->visibleIn($perimeter, array_values($matches->pluck('proposal_id')->all()))
            ->where('status', ProposalStatusEnum::Open)->reviewEntries()->where('action', ProposalActionEnum::Create);
        if ($before !== null) {
            $proposals->where(static fn (Builder $older): Builder => $older
                ->where('created_at', '<', $before->created_at)->orWhere(static fn (Builder $sameTime): Builder => $sameTime
                ->where('created_at', $before->created_at)->where('id', '<', $before->id)));
        }

        return $proposals->orderBy('created_at')->orderBy('id')->first();
    }

    /** Origin access is never widened. Case evidence keeps its own access checks during review. */
    private function hasEquivalentAudience(?Item $first, ?Item $second): bool
    {
        if ($first === null || $second === null || $first->personal_data_consent_id !== null || $second->personal_data_consent_id !== null
            || $first->organisation_id !== $second->organisation_id || $first->source_id !== $second->source_id
            || $first->company_id !== $second->company_id || $first->product_id !== $second->product_id
            || $first->area !== $second->area || $first->visibility !== $second->visibility) {
            return false;
        }
        $firstPath = PerimeterData::normalisePath($first->path);
        $secondPath = PerimeterData::normalisePath($second->path);
        if ($firstPath === $secondPath) {
            return true;
        }
        if (dirname($firstPath) !== dirname($secondPath)) {
            return false;
        }

        // Folder grants cover both siblings. An exact record prefix can distinguish them.
        $constraints = DB::table('resource_grants')->useWritePdo()->where('organisation_id', $first->organisation_id)
            ->where('resource_type', BrainResourceRegistryService::RESOURCE)->whereNull('revoked_at')
            ->whereIn('scope_public_id', array_filter([$first->organisation_id, $first->company_id, $first->product_id]))
            ->pluck('constraints');
        foreach ($constraints as $stored) {
            $constraint = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);
            $branches = $constraint['access.any-of'] ?? [$constraint];
            $prefixes = array_column(array_column($branches, BrainResourceRegistryService::PATH_PREFIXES), 'value');
            if (in_array($firstPath, $prefixes, true) !== in_array($secondPath, $prefixes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The draft a retry key was counted on, carrying this caller and the fingerprint of that report.
     * It is never saved.
     */
    public function boundDuplicate(PerimeterData $perimeter, ApiKey $key, IdempotencyKeyData $binding): ?Proposal
    {
        $submission = DB::table('agent_lesson_submissions')->useWritePdo()
            ->where('api_key_id', $key->id)->where('idempotency_key', $binding->key)->first();
        if ($submission === null) {
            return null;
        }

        $proposal = Proposal::query()->useWritePdo()->visibleIn($perimeter, [(string) $submission->proposal_id])->first()
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');

        return $this->asSubmittedBy($proposal, $perimeter, $key)
            ->forceFill([
                'id' => $proposal->id, 'idempotency_fingerprint' => $submission->idempotency_fingerprint,
                'lesson_case_result' => $submission->case_result,
            ]);
    }

    /** Resolve retained submission IDs through live, scope-checked canonical proposals. */
    public function canonical(PerimeterData $perimeter, Proposal $proposal): Proposal
    {
        $id = $proposal->canonical_proposal_id ?? $proposal->id;

        return Proposal::query()->useWritePdo()->visibleIn($perimeter, [$id])->whereNull('canonical_proposal_id')->first()
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');
    }

    private function asSubmittedBy(Proposal $proposal, PerimeterData $perimeter, ApiKey $key): Proposal
    {
        return $proposal->replicate()->forceFill(['proposed_by_principal_id' => $perimeter->principalId, 'api_key_id' => $key->id]);
    }

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $evidence */
    public function recordDraft(string $proposalId, string $lessonId, string $taskItemId, ApiKey $key, AgentLessonSignalData $signal, array $evidence): void
    {
        DB::table('agent_lesson_submissions')->insert(['proposal_id' => $proposalId, 'created_at' => now('UTC')]);
        $this->recordOccurrence($lessonId, $taskItemId, $key, $signal, $evidence, isOrigin: true);
    }

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $evidence */
    private function recordOccurrence(string $lessonId, string $taskItemId, ApiKey $key, AgentLessonSignalData $signal, array $evidence, bool $isOrigin = false, bool $isFollowUp = false): string
    {
        $occurrences = DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId);
        if ((clone $occurrences)->where('task_item_id', $taskItemId)->exists()) {
            return 'already_recorded';
        }
        $limit = $isFollowUp ? self::MAX_PUBLISHED_FOLLOW_UPS : self::MAX_OCCURRENCES;
        if ((clone $occurrences)->where('is_follow_up', $isFollowUp)->count() >= $limit) {
            return 'at_capacity';
        }

        $occurrences->insert([
            'lesson_id' => $lessonId, 'task_item_id' => $taskItemId, 'is_origin' => $isOrigin,
            'operator_key' => $this->cases->operatorKey($lessonId, $key->created_by),
            'recorded_on' => now('UTC')->toDateString(),
            'counted_on' => $isOrigin || $isFollowUp ? null : $this->cases->countedOn($lessonId, $signal->session),
            'is_follow_up' => $isFollowUp,
            'agent_session_id' => $signal->session, 'signal' => $signal->signal->value,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
        ]);

        return 'added';
    }

    /** Opening a canonical draft uses backlog space. Reporting on one does not. */
    public function assertCapacity(PerimeterData $perimeter, ApiKey $key, Source $source): void
    {
        $limit = app(AgentLessonSettingsService::class)->sharedDraftLimits($source->organisation_id)[2];
        if ($this->openCount($perimeter->principalId, $key, $source->organisation_id, (string) $source->product_id) >= $limit) {
            throw new ContractException(ContractErrorCodeEnum::QuotaExceeded, $this->backlogProblem($limit));
        }
    }

    public function capacityProblem(string $principalId, ApiKey $key, string $organisationId, string $productId): ?string
    {
        return $this->capacity($principalId, $key, $organisationId, $productId)['problem'];
    }

    /** @return array{problem: string|null, rate_per_hour: int, burst: int, drafts_remaining: int, retry_after_seconds: int, open_drafts: int, open_drafts_remaining: int} */
    public function capacity(string $principalId, ApiKey $key, string $organisationId, string $productId): array
    {
        $allowance = $this->rate->allowance($organisationId, $key);
        $open = $this->openCount($principalId, $key, $organisationId, $productId);
        $openRemaining = max(0, $allowance['open_drafts'] - $open);

        return [
            ...$allowance,
            'open_drafts_remaining' => $openRemaining,
            'problem' => match (true) {
                $allowance['retry_after_seconds'] > 0 => 'This connection reached its lesson draft rate limit. Retry in '.$allowance['retry_after_seconds'].' seconds.',
                $openRemaining === 0 => $this->backlogProblem($allowance['open_drafts']),
                default => null,
            },
        ];
    }

    private function openCount(string $principalId, ApiKey $key, string $organisationId, string $productId): int
    {
        return Proposal::query()->useWritePdo()->where('organisation_id', $organisationId)->where('product_id', $productId)
            ->where('action', ProposalActionEnum::Create)->open()->reviewEntries()
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%')
            ->whereIn('source_id', Source::query()->select('id')->where('organisation_id', $organisationId)->where('provider', SourceProviderEnum::Native))
            ->where(static fn (Builder $query): Builder => $query->where('proposed_by_principal_id', $principalId)
                ->when($key->created_by !== null, static fn (Builder $query): Builder => $query->orWhereIn('api_key_id', ApiKey::query()->where('created_by', $key->created_by)->select('id'))))
            ->count();
    }

    private function backlogProblem(int $limit): string
    {
        return 'The limit of '.$limit.' open lesson drafts for this product is reached. A person has to review some before another draft can be opened.';
    }

    /** Identifies equal lessons regardless of case, spacing and punctuation. */
    public static function contentSignature(AgentLessonData $lesson): string
    {
        return hash_hmac('sha256', json_encode([
            'lesson_content', $lesson->productId, $lesson->activityType, $lesson->outcomeKind,
            self::normalise($lesson->situation), self::normalise($lesson->whatHappened), self::normalise($lesson->takeaway),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function normalise(string $text): string
    {
        $folded = mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text);

        return trim((string) preg_replace('/[\p{P}\p{Z}\s]+/u', ' ', $folded)) ?: $folded;
    }
}
