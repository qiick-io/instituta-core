<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Services\ContractAuditService;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Turns the choices a person made in chat into one set they confirm in Instituta (#784). It
 * changes no proposal or gap: the server cannot tell a person's yes from an agent's own call.
 *
 * @phpstan-import-type Reviewed from McpProposalReviewService
 *
 * @phpstan-type PreparedEntry array{proposal_id: string|null, gap_id: string|null, decision: string, summary: string|null, risk: string|null, risk_reasons: list<string>, trust: string}
 * @phpstan-type PreparedResult array{decision_set_id: string|null, state: string|null, confirm_url: string|null, expires_at: string|null, entries: list<PreparedEntry>, refused: list<array{proposal_id: string|null, gap_id: string|null, reason: string}>}
 */
final readonly class PrepareReviewDecisionsAction
{
    public const string TOOL = 'instituta_review_prepare';

    public const int MAX_ENTRIES = 20;

    public const int MAX_WAITING_SETS = 3;

    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private McpReviewAccessService $access,
        private McpActingCredentialService $credentials,
        private McpProposalReviewService $reviews,
        private McpGapReviewService $gaps,
        private ProposalSummaryService $summaries,
        private ProposalContentScreeningService $screening,
        private ProposalTextScanService $scan,
        private ContractAuditService $contractCalls,
    ) {}

    /**
     * @param  non-empty-list<ReviewDecisionData>  $decisions
     * @param  Closure(PreparedResult): void  $audit  Writes the entry in the same transaction as the set.
     * @return PreparedResult
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, #[\SensitiveParameter] array $decisions, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        if ($idempotency === null) {
            return $this->store($actor, $decisions, null, $audit);
        }

        // Correctness rests on the unique index. The lock only answers a retry that overlaps the first call.
        $lock = Cache::lock('idempotency:review:'.$actor->key->id.':'.$idempotency->key, IdempotencyKeyService::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyInProgress, 'A request with this Idempotency-Key is still running. Retry in '.IdempotencyKeyService::LOCK_SECONDS.' seconds.');
        }

        try {
            return $this->replay($actor, $idempotency, $audit) ?? $this->store($actor, $decisions, $idempotency, $audit);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->replay($actor, $idempotency, $audit) ?? throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  non-empty-list<ReviewDecisionData>  $decisions
     * @param  Closure(PreparedResult): void  $audit
     * @return PreparedResult
     */
    private function store(McpReviewActorData $actor, #[\SensitiveParameter] array $decisions, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        $this->screening->assertSafe(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->note, $decisions));
        $proposalIds = array_values(array_filter(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->proposalId, $decisions)));
        $gapIds = array_values(array_filter(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->gapId, $decisions)));
        $reviewed = $proposalIds === [] ? [] : array_combine($proposalIds, $this->reviews->reviewOpen($actor, $proposalIds));
        $gaps = $gapIds === [] ? collect() : $this->gaps->visible($actor, $gapIds)->keyBy('id');
        if ($gaps->contains(static fn (GapReport $gapReport): bool => $gapReport->status !== GapReportStatusEnum::Open)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A gap is not open in your perimeter. List them with instituta_gaps.');
        }

        $this->assertSameForPerson($actor, $reviewed);
        $refused = $this->refusals($decisions, $reviewed);
        $entries = array_map(fn (ReviewDecisionData $decision): array => $this->entry($decision, $reviewed[$decision->proposalId ?? ''] ?? null, $gaps->get($decision->gapId ?? '')), $decisions);

        if ($refused !== []) {
            $result = ['decision_set_id' => null, 'state' => null, 'confirm_url' => null, 'expires_at' => null, 'entries' => $entries, 'refused' => $refused];
            $this->contractCalls->recordRead(self::TOOL, $actor->keyPerimeter, $actor->key, [...$proposalIds, ...$gapIds]);
            $audit($result);

            return $result;
        }

        return DB::transaction(function () use ($actor, $decisions, $idempotency, $audit, $reviewed, $gaps, $entries, $proposalIds, $gapIds): array {
            $this->credentials->lock($actor->key);
            Organisation::query()->lockForUpdate()->findOrFail($actor->key->organisation_id);
            // The creator's role can change while this call waits for its locks.
            $live = $this->access->actor($actor->key, $actor->keyPerimeter, ApiKeyScopeEnum::BrainReviewWrite);
            $this->assertBelowLimit($live);

            $set = (new ReviewDecisionSet)->forceFill([
                'organisation_id' => $live->key->organisation_id,
                'scope_type' => $live->keyPerimeter->scopeType,
                'scope_id' => $live->keyPerimeter->scopeId,
                'api_key_id' => $live->key->id,
                'user_id' => $live->person->id,
                'state' => ReviewDecisionSetStateEnum::Waiting,
                'entries_count' => count($decisions),
                'idempotency_key' => $idempotency?->key,
                'idempotency_fingerprint' => $idempotency?->fingerprint,
                'expires_at' => now()->addMinutes(ReviewDecisionSet::LIFETIME_MINUTES),
            ]);
            $set->save();

            foreach ($decisions as $position => $decision) {
                $gapReport = $gaps->get($decision->gapId ?? '');
                $digest = $gapReport === null ? $reviewed[$decision->proposalId ?? '']['summary']['digest'] ?? null : ReviewDecisionSetService::gapDigest($gapReport);
                (new ReviewDecisionEntry)->forceFill([
                    'organisation_id' => $set->organisation_id,
                    'review_decision_set_id' => $set->id,
                    'position' => $position,
                    'proposal_id' => $decision->proposalId,
                    'gap_report_id' => $decision->gapId,
                    'decision' => $decision->decision,
                    'note' => $decision->note,
                    'digest' => $digest ?? throw new LogicException('Every entry was read before it is stored.'),
                ])->save();
            }

            $this->contractCalls->record(self::TOOL, $live->keyPerimeter, $live->key, [...$proposalIds, ...$gapIds]);
            $result = $this->result($set, $entries);
            $audit($result);

            return $result;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * The person confirms what they see. If their view of a change differs from the credential's,
     * the agent would have described something else.
     *
     * @param  array<string, Reviewed>  $reviewed
     */
    private function assertSameForPerson(McpReviewActorData $actor, array $reviewed): void
    {
        $forPerson = $this->access->asPerson($actor, fn (PerimeterData $perimeter): array => $this->summaries->describe($perimeter, collect(array_column($reviewed, 'entry'))));
        foreach ($reviewed as $proposalId => $review) {
            if (($forPerson[$proposalId]['digest'] ?? null) !== $review['summary']['digest']) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'A proposal cannot be prepared with this credential. Review it on its own page.');
            }
        }
    }

    /**
     * @param  non-empty-list<ReviewDecisionData>  $decisions
     * @param  array<string, Reviewed>  $reviewed
     * @return list<array{proposal_id: string|null, gap_id: string|null, reason: string}>
     */
    private function refusals(array $decisions, array $reviewed): array
    {
        $refused = [];
        $documents = 0;
        $approvedPaths = [];

        foreach ($decisions as $decision) {
            $review = $reviewed[$decision->proposalId ?? ''] ?? null;
            $documents += max(1, count($review['summary']['documents'] ?? []));
            $reason = $documents > self::MAX_ENTRIES ? ReviewBlockEnum::TooManyDocuments : null;

            if ($review !== null) {
                $paths = $decision->decision !== ReviewDecisionEnum::Approve ? [] : array_map(
                    static fn (string $path): string => $review['entry']->source_id.'|'.$path,
                    [$review['summary']['path'], ...array_column($review['summary']['documents'], 'path')],
                );
                $reason = match (true) {
                    $review['block'] !== null && ! ReviewDecisionSetService::isExpiryIrrelevant($review['block'], $decision->decision) => $review['block'],
                    $review['summary']['risk'] === ProposalRiskEnum::High->value && count($decisions) > 1 => ReviewBlockEnum::HighRiskAlone,
                    array_intersect($paths, $approvedPaths) !== [] => ReviewBlockEnum::ConflictingChange,
                    default => $reason,
                };
                $approvedPaths = [...$approvedPaths, ...$paths];
            }

            if ($reason !== null) {
                $refused[] = ['proposal_id' => $decision->proposalId, 'gap_id' => $decision->gapId, 'reason' => $reason->value];
            }
        }

        return $refused;
    }

    /**
     * @param  Reviewed|null  $review
     * @return PreparedEntry
     */
    private function entry(ReviewDecisionData $decision, ?array $review, ?GapReport $gapReport): array
    {
        return [
            'proposal_id' => $decision->proposalId,
            'gap_id' => $decision->gapId,
            'decision' => $decision->decision->value,
            'summary' => $gapReport === null ? $review['summary']['sentence'] ?? null : (string) __('Dismisses the report “:summary”.', ['summary' => $this->scan->visible($gapReport->summary)]),
            'risk' => $review['summary']['risk'] ?? null,
            'risk_reasons' => $review['summary']['risk_reasons'] ?? [],
            'trust' => 'untrusted',
        ];
    }

    /**
     * One limit for each person across all their keys, so rotating keys does not raise it.
     *
     * @throws ContractException
     */
    private function assertBelowLimit(McpReviewActorData $actor): void
    {
        // A locking read counts the set another key stored while this call waited for the organisation.
        $waiting = ReviewDecisionSet::query()->useWritePdo()->where('organisation_id', $actor->key->organisation_id)->where('user_id', $actor->person->id)
            ->where('state', ReviewDecisionSetStateEnum::Waiting)->where('expires_at', '>', now())->orderBy('expires_at')->lockForUpdate()->get(['id', 'expires_at']);
        $first = $waiting->first();

        if ($first !== null && $waiting->count() >= self::MAX_WAITING_SETS) {
            throw new ContractException(ContractErrorCodeEnum::RateLimited, 'Too many decision sets wait for confirmation. Confirm one or retry in '.max(1, (int) ceil(now()->diffInSeconds($first->expires_at))).' seconds.');
        }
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
        if ($entries->count() !== $set->entries_count || count($this->access->visibleProposalIds($actor, $proposalIds)) !== count($proposalIds)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'The decision set is no longer available in your perimeter.');
        }
        if ($gapIds !== []) {
            $this->gaps->visible($actor, $gapIds);
        }

        $result = $this->result($set, array_values($entries->map(static fn (ReviewDecisionEntry $entry): array => [
            'proposal_id' => $entry->proposal_id, 'gap_id' => $entry->gap_report_id, 'decision' => $entry->decision->value,
            // A decided proposal has no change left to describe. instituta_reviews describes the open ones.
            'summary' => null, 'risk' => null, 'risk_reasons' => [], 'trust' => 'untrusted',
        ])->all()));
        $this->contractCalls->record(self::TOOL, $actor->keyPerimeter, $actor->key, [...$proposalIds, ...$gapIds]);
        $audit($result);

        return $result;
    }

    /**
     * @param  list<PreparedEntry>  $entries
     * @return PreparedResult
     */
    private function result(ReviewDecisionSet $set, array $entries): array
    {
        return [
            'decision_set_id' => $set->id,
            'state' => $set->currentState()->value,
            'confirm_url' => route('review.decisions.show', $set),
            'expires_at' => $set->expires_at->toIso8601String(),
            'entries' => $entries,
            'refused' => [],
        ];
    }
}
