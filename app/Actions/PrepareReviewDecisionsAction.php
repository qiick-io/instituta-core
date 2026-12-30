<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\DecisionNotificationEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Jobs\PrepareGapReviewDecisionsJob;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Services\AgentLessonDecisionService;
use App\Services\ContractAuditService;
use App\Services\GapReviewDecisionService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpProposalReviewService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalSummaryService;
use App\Services\ProposalTextScanService;
use App\Services\ReviewDecisionSetService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Turns the choices a person made in chat into one set they confirm in Instituta (#784). It
 * changes no proposal or gap: the server cannot tell a person's yes from an agent's own call.
 *
 * @phpstan-import-type Reviewed from McpProposalReviewService
 * @phpstan-import-type ReviewedLesson from McpProposalReviewService
 * @phpstan-import-type LessonDraft from AgentLessonDecisionService
 *
 * @phpstan-type PreparedEntry array{proposal_id: string|null, gap_id: string|null, decision: string, summary: string|null, risk: string|null, risk_reasons: list<string>, trust: string}
 * @phpstan-type RefusedEntry array{proposal_id: string|null, gap_id: string|null, reason: string, message?: string}
 * @phpstan-type PreparedResult array{decision_set_id: string|null, state: string|null, confirm_url: string|null, review_url?: string, expires_at: string|null, reference: string|null, notification: string|null, entries: list<PreparedEntry>, refused: list<RefusedEntry>}
 */
final readonly class PrepareReviewDecisionsAction
{
    public const string TOOL = 'instituta_review_prepare';

    /** Decisions in one set. A lesson is short, so one set can hold those of many products. */
    public const int MAX_ENTRIES = 100;

    /** Bounds request validation and the organisation lock while allowing a large triage in one set. */
    public const int MAX_GAP_ENTRIES = 2000;

    /** Documents under ordinary proposals in one set. Each can be long. */
    public const int MAX_DOCUMENTS = 20;

    /** Replies, linked PRs and duplicate targets require per-gap database checks. */
    private const int INLINE_GAP_CHECK_LIMIT = 20;

    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private McpReviewAccessService $access,
        private McpActingCredentialService $credentials,
        private McpProposalReviewService $reviews,
        private McpGapReviewService $gaps,
        private GapReviewDecisionService $gapDecisions,
        private ProposalSummaryService $summaries,
        private ProposalContentScreeningService $screening,
        private ProposalTextScanService $scan,
        private ContractAuditService $contractCalls,
        private AgentLessonDecisionService $lessonDecisions,
        private StoreReviewDecisionSetAction $storeSet,
        private NotifyPreparedDecisionsAction $notify,
    ) {}

    /**
     * @param  list<ReviewDecisionData>  $decisions
     * @param  Closure(PreparedResult): void  $audit  Writes the entry in the same transaction as the set.
     * @param  list<array{proposal_id: null, gap_id: string, reason: string, message: string}>  $inputRefusals
     * @return PreparedResult
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, #[\SensitiveParameter] array $decisions, ?IdempotencyKeyData $idempotency, Closure $audit, array $inputRefusals = []): array
    {
        if ($idempotency === null) {
            return $this->store($actor, $decisions, null, $audit, $inputRefusals);
        }

        // Correctness rests on the unique index. The lock only answers a retry that overlaps the first call.
        $lock = Cache::lock('idempotency:review:'.$actor->key->id.':'.$idempotency->key, IdempotencyKeyService::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyInProgress, 'A request with this Idempotency-Key is still running. Retry in '.IdempotencyKeyService::LOCK_SECONDS.' seconds.');
        }

        try {
            return $this->replay($actor, $idempotency, $audit) ?? $this->store($actor, $decisions, $idempotency, $audit, $inputRefusals);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->replay($actor, $idempotency, $audit) ?? throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<ReviewDecisionData>  $decisions
     * @param  Closure(PreparedResult): void  $audit
     * @param  list<array{proposal_id: null, gap_id: string, reason: string, message: string}>  $inputRefusals
     * @return PreparedResult
     */
    private function store(McpReviewActorData $actor, #[\SensitiveParameter] array $decisions, ?IdempotencyKeyData $idempotency, Closure $audit, array $inputRefusals): array
    {
        if (count($decisions) > self::MAX_GAP_ENTRIES) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'A set can hold up to '.self::MAX_GAP_ENTRIES.' decisions.');
        }

        $proposalNotes = array_values(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->note,
            array_filter($decisions, static fn (ReviewDecisionData $decision): bool => $decision->proposalId !== null)));
        $this->screening->assertSafe($proposalNotes);
        $this->screening->assertNoInlineCredentials(array_values(array_filter($proposalNotes, is_string(...))));
        $proposalIds = array_values(array_filter(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->proposalId, $decisions)));
        $gapIds = array_values(array_filter(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->gapId, $decisions)));
        if (count($proposalIds) > self::MAX_ENTRIES) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'A set can hold up to '.self::MAX_ENTRIES.' proposals and lessons.');
        }
        $lessons = $this->reviews->lessons($actor, $proposalIds);
        foreach ($decisions as $decision) {
            if ($decision->reviewVersion === null) {
                continue;
            }

            $lesson = $lessons[$decision->proposalId ?? ''] ?? null;
            if ($lesson === null || ! hash_equals($this->reviews->reviewVersion($lesson), $decision->reviewVersion)) {
                throw new ContractException(ContractErrorCodeEnum::StaleBase, 'A lesson changed or is no longer reviewable. Read a fresh preview.');
            }
        }
        $ordinaryIds = array_values(array_diff($proposalIds, array_keys($lessons)));
        $reviewed = $ordinaryIds === [] ? [] : array_combine($ordinaryIds, $this->reviews->reviewOpen($actor, $ordinaryIds));
        $gaps = $this->gaps->visibleReports($actor, $gapIds)->keyBy('id');
        $isQueued = count(array_filter($decisions, static fn (ReviewDecisionData $decision): bool => in_array($decision->decision, [ReviewDecisionEnum::AnswerOnly, ReviewDecisionEnum::LinkedPr], true)
            || isset($decision->gapDetails['duplicate_of']))) > self::INLINE_GAP_CHECK_LIMIT;

        $personDrafts = $this->readForPerson($actor, $reviewed, $lessons);
        $candidates = [
            ...array_map(static fn (array $review): array => ReviewDecisionSetService::candidate($review['entry'], $review['summary'], $review['block']), $reviewed),
            ...array_map(static fn (array $lesson): array => ReviewDecisionSetService::lessonCandidate(
                $lesson['entry'], $personDrafts[$lesson['entry']->id], $lesson['block'],
            ), $lessons),
        ];
        $gapRefusals = $this->gapRefusals($actor, $decisions, $gaps, $isQueued);
        $allGapRefusals = [...$inputRefusals, ...array_values($gapRefusals)];
        $accepted = array_values(array_filter($decisions,
            static fn (ReviewDecisionData $decision): bool => ! isset($gapRefusals[$decision->gapId ?? ''])));
        $proposalRefusals = ReviewDecisionSetService::refusals($accepted, $candidates);
        $refused = [...$proposalRefusals, ...$allGapRefusals];
        $entries = array_map(fn (ReviewDecisionData $decision): array => $this->entry(
            $decision, $reviewed[$decision->proposalId ?? ''] ?? null, $lessons[$decision->proposalId ?? ''] ?? null, $gaps->get($decision->gapId ?? ''),
        ), $accepted);
        $digests = [...array_column($candidates, 'digest', 'id'), ...$gaps->map(ReviewDecisionSetService::gapDigest(...))->all()];
        $versions = array_map($this->reviews->reviewVersion(...), $lessons);

        if ($proposalRefusals !== [] || $accepted === []) {
            $result = ['decision_set_id' => null, 'state' => null, 'confirm_url' => null, 'expires_at' => null, 'reference' => null, 'notification' => null, 'entries' => $entries, 'refused' => $refused];
            $this->contractCalls->recordRead(self::TOOL, $actor->keyPerimeter, $actor->key, [...$proposalIds, ...$gapIds]);
            $audit($result);

            return $result;
        }

        return DB::transaction(function () use ($actor, $accepted, $idempotency, $audit, $digests, $entries, $proposalIds, $gapIds, $versions, $allGapRefusals, $refused, $isQueued): array {
            $key = $this->credentials->lock($actor->key);
            Organisation::query()->lockForUpdate()->findOrFail($actor->key->organisation_id);
            // The creator's role can change while this call waits for its locks.
            $live = $this->access->actor($key, $actor->keyPerimeter, ApiKeyScopeEnum::BrainReviewWrite);
            ReviewDecisionSetService::assertBelowLimit((string) $live->key->organisation_id, $live->person->id);

            $set = $this->storeSet->execute([
                'organisation_id' => $live->key->organisation_id,
                'scope_type' => $live->keyPerimeter->scopeType,
                'scope_id' => $live->keyPerimeter->scopeId,
                'api_key_id' => $live->key->id,
                'user_id' => $live->person->id,
                'idempotency_key' => $idempotency?->key,
                'idempotency_fingerprint' => $idempotency?->fingerprint,
                'preparation_refusals' => $allGapRefusals === [] ? null : $allGapRefusals,
            ], $accepted, $digests, $versions, $isQueued ? ReviewDecisionSetStateEnum::Preparing : ReviewDecisionSetStateEnum::Waiting);

            $this->contractCalls->record(self::TOOL, $live->keyPerimeter, $live->key, [...$proposalIds, ...$gapIds]);
            if ($isQueued) {
                DB::afterCommit(static fn () => rescue(static fn () => PrepareGapReviewDecisionsJob::dispatchSet($set->id)));
            }
            $result = $this->result($set, $isQueued ? [] : $entries,
                $isQueued ? null : $this->notify->execute($set, $live->person), $refused);
            $audit($result);

            return $result;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Screen text before storage and keep the original reports of duplicate archives out of the selected archives.
     *
     * @param  list<ReviewDecisionData>  $decisions
     * @param  Collection<string, GapReport>  $gaps
     * @return array<string, array{proposal_id: null, gap_id: string, reason: string, message: string}>
     */
    private function gapRefusals(McpReviewActorData $actor, array $decisions, Collection $gaps, bool $isQueued): array
    {
        $textByGapId = $archived = $refused = [];
        foreach ($decisions as $decision) {
            if ($decision->gapId === null || ! $gaps->has($decision->gapId)) {
                continue;
            }

            $fields = array_values(array_filter([$decision->note, $decision->gapDetails['answer'] ?? null,
                $decision->gapDetails['pr_url'] ?? null, ...array_column($decision->gapDetails['citations'] ?? [], 'quote'),
                ...array_column($decision->gapDetails['citations'] ?? [], 'anchor')], is_string(...)));
            if ($fields !== []) {
                $textByGapId[$decision->gapId] = $fields;
            }

            if (in_array($decision->decision, [ReviewDecisionEnum::Archive, ReviewDecisionEnum::Dismiss], true)) {
                $archived[$decision->gapId] = true;
            }
        }

        $textRefusals = $this->screening->shortTextRefusals($textByGapId);
        foreach ($decisions as $decision) {
            $gapId = $decision->gapId;
            if ($gapId === null) {
                continue;
            }

            try {
                $gap = $gaps->get($gapId) ?? throw $this->gaps->notOpen([$gapId]);
                if (isset($textRefusals[$gapId])) {
                    throw $textRefusals[$gapId];
                }

                $original = strtolower($decision->gapDetails['duplicate_of'] ?? '');
                if ($original !== $gapId && isset($archived[$original])) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Keep the original report when archiving its duplicates in the same set.');
                }

                if ($isQueued) {
                    $this->gapDecisions->assertInput($decision->decision, $decision->gapDetails);
                } else {
                    $this->gapDecisions->assertUsable($actor, $gap, $decision->decision, $decision->gapDetails);
                }
            } catch (ContractException $exception) {
                $refused[$gapId] = GapReviewDecisionService::refusal($gapId, $exception);
            }
        }

        return $refused;
    }

    /**
     * The person confirms what they see. If their view of a change differs from the credential's,
     * the agent would have described something else.
     *
     * @param  array<string, Reviewed>  $reviewed
     * @param  array<string, ReviewedLesson>  $lessons
     * @return array<string, LessonDraft>
     */
    private function readForPerson(McpReviewActorData $actor, array $reviewed, array $lessons): array
    {
        [$forPerson, $drafts] = $this->access->asPerson($actor, fn (PerimeterData $perimeter): array => [
            $this->summaries->describe($perimeter, collect(array_column($reviewed, 'entry'))),
            $this->lessonDecisions->drafts($perimeter, collect(array_column($lessons, 'entry'))),
        ]);
        foreach ($reviewed as $proposalId => $review) {
            if (($forPerson[$proposalId]['digest'] ?? null) !== $review['summary']['digest']) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'A proposal cannot be prepared with this credential. Review it on its own page.');
            }
        }
        foreach ($lessons as $proposalId => $lesson) {
            if (($drafts[$proposalId]['text'] ?? null) !== $lesson['draft']['text']) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'A lesson cannot be prepared with this credential. Review it on its own page.');
            }
        }

        return $drafts;
    }

    /**
     * @param  Reviewed|null  $review
     * @param  ReviewedLesson|null  $lesson
     * @return PreparedEntry
     */
    private function entry(ReviewDecisionData $decision, ?array $review, ?array $lesson, ?GapReport $gapReport): array
    {
        return [
            'proposal_id' => $decision->proposalId,
            'gap_id' => $decision->gapId,
            'decision' => $decision->decision->value,
            'summary' => match (true) {
                $gapReport !== null && $decision->gapDetails !== null => $this->scan->visible($gapReport->summary),
                $gapReport !== null => (string) __('Dismisses the report “:summary”.', ['summary' => $this->scan->visible($gapReport->summary)]),
                $lesson !== null => (string) __('Agent lesson: “:takeaway”', ['takeaway' => $lesson['draft']['text']['takeaway']]),
                default => $review['summary']['sentence'] ?? null,
            },
            'risk' => $review['summary']['risk'] ?? null,
            'risk_reasons' => $review['summary']['risk_reasons'] ?? [],
            'trust' => 'untrusted',
        ];
    }

    /**
     * The current state of the first set, only while the credential can still read all of it.
     *
     * @param  Closure(PreparedResult): void  $audit
     * @return PreparedResult|null
     */
    private function replay(McpReviewActorData $actor, IdempotencyKeyData $idempotency, Closure $audit): ?array
    {
        $set = ReviewDecisionSet::query()->useWritePdo()->where('api_key_id', $actor->key->id)->where('idempotency_key', $idempotency->key)->first();
        if ($set === null) {
            return null;
        }

        if (! hash_equals((string) $set->idempotency_fingerprint, $idempotency->fingerprint)) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different request.');
        }

        $entries = $set->entries()->get();
        $proposalIds = array_values($entries->pluck('proposal_id')->filter()->all());
        $gapIds = array_values($entries->pluck('gap_report_id')->filter()->all());
        if ($entries->count() !== $set->entries_count || count($this->access->visibleEntryIds($actor, $proposalIds)) !== count($proposalIds)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'The decision set is no longer available in your perimeter.');
        }
        if ($gapIds !== []) {
            $this->gaps->visible($actor, $gapIds);
        }

        $result = $this->result($set, array_values($entries->map(static fn (ReviewDecisionEntry $entry): array => [
            'proposal_id' => $entry->proposal_id, 'gap_id' => $entry->gap_report_id, 'decision' => $entry->decision->value,
            // A decided proposal has no change left to describe. instituta_reviews describes the open ones.
            'summary' => null, 'risk' => null, 'risk_reasons' => [], 'trust' => 'untrusted',
        ])->all()), refused: $set->preparation_refusals ?? []);
        if ($set->state === ReviewDecisionSetStateEnum::Preparing) {
            $result['entries'] = [];
        }
        $this->contractCalls->record(self::TOOL, $actor->keyPerimeter, $actor->key, [...$proposalIds, ...$gapIds]);
        $audit($result);

        return $result;
    }

    /**
     * @param  list<PreparedEntry>  $entries
     * @param  list<RefusedEntry>  $refused
     * @return PreparedResult
     */
    private function result(ReviewDecisionSet $set, array $entries, ?DecisionNotificationEnum $notification = null, array $refused = []): array
    {
        $state = $set->currentState();

        return [
            'decision_set_id' => $set->id,
            'state' => $state->value,
            ...($state === ReviewDecisionSetStateEnum::Preparing ? ['review_url' => route('review.decisions.show', $set)] : []),
            'confirm_url' => $set->state === ReviewDecisionSetStateEnum::Preparing || $set->entries_count === 0 ? null : route('review.decisions.show', $set),
            'expires_at' => $set->expires_at->toIso8601String(),
            'reference' => $set->reference(),
            'notification' => $notification?->value,
            'entries' => $entries,
            'refused' => $refused,
        ];
    }
}
