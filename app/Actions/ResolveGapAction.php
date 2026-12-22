<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Data\ResolveGapData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\GapTriageOutcomeEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Models\EvidenceDependency;
use App\Models\GapReport;
use App\Models\GapResolution;
use App\Models\GapTriage;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\ContractAuditService;
use App\Services\GapDraftPolicyService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\Mcp\McpGapReviewService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\ProposalContentScreeningService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Records what an owner's agent found for open gaps (#753): a cited draft that always waits for a
 * signed-in reviewer, or one line on what is missing. It never closes a gap or changes the brain.
 *
 * @phpstan-type GapResult array{outcome: string, gap_ids: list<string>, proposal_id?: string, status?: string, review_url?: string, routing_reason?: string}
 */
final readonly class ResolveGapAction
{
    public const string TOOL = 'instituta_gap_resolve';

    public const int MAX_OPEN_DRAFTS_PER_CREATOR_AND_AREA = 20;

    public const int MAX_OPEN_DRAFTS_PER_ORGANISATION = 100;

    /** Cited items and the sources they inherit. */
    private const int MAX_SOURCES = 100;

    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private McpReviewAccessService $access,
        private McpActingCredentialService $credentials,
        private McpGapReviewService $gaps,
        private GapDraftPolicyService $drafts,
        private ProposeBrainChangeAction $propose,
        private ProposalContentScreeningService $screening,
        private ContractAuditService $contractCalls,
    ) {}

    /**
     * @param  Closure(GapResult): void  $audit  Writes the success entry in the same transaction as the result.
     * @return GapResult
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, #[\SensitiveParameter] ResolveGapData $payload, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        if ($idempotency === null) {
            return $this->store($actor, $payload, null, $audit);
        }

        // Correctness rests on the unique index. The lock only answers a retry that overlaps the first call.
        $lock = Cache::lock('idempotency:gap:'.$actor->key->id.':'.$idempotency->key, IdempotencyKeyService::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyInProgress, 'A request with this Idempotency-Key is still running. Retry in '.IdempotencyKeyService::LOCK_SECONDS.' seconds.');
        }

        try {
            return $this->replay($actor, $idempotency, $audit) ?? $this->store($actor, $payload, $idempotency, $audit);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->replay($actor, $idempotency, $audit) ?? throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  Closure(GapResult): void  $audit
     * @return GapResult
     */
    private function store(McpReviewActorData $actor, #[\SensitiveParameter] ResolveGapData $payload, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        $this->screening->assertSafe([$payload->missing, $payload->couldAnswerRole]);
        // A draft that lost a source must not block a new result.
        app(WithdrawUnsupportedGapDraftsAction::class)->execute($actor->key->organisation_id);

        if ($payload->change === null) {
            return DB::transaction(function () use ($actor, $payload, $idempotency, $audit): array {
                $this->credentials->lock($actor->key);
                Organisation::query()->lockForUpdate()->findOrFail($actor->key->organisation_id);
                $result = $this->record($actor, $payload, $idempotency, null);
                $this->contractCalls->record(self::TOOL, $actor->keyPerimeter, $actor->key, $payload->gapIds);
                $audit($result);

                return $result;
            }, self::TRANSACTION_ATTEMPTS);
        }

        $target = $this->drafts->target($actor, $payload->change);
        $this->drafts->assertNotGoverning($target, $payload->change);

        // The proposal action holds the credential and organisation locks when it calls back, and
        // a refusal here rolls the proposal back with everything it wrote.
        return $this->propose->execute(
            $actor->keyPerimeter,
            $actor->key,
            $target === null ? $payload->change : $payload->change->forStableKey($target->stable_key),
            ProposeBrainChangeAction::GAP_DRAFT_SURFACE,
            prepareResult: function (Proposal $proposal) use ($actor, $payload, $idempotency, $audit): array {
                $result = $this->record($actor, $payload, $idempotency, $proposal);
                $audit($result);

                return $result;
            },
        );
    }

    /**
     * @return GapResult
     *
     * @throws ContractException
     */
    private function record(McpReviewActorData $original, #[\SensitiveParameter] ResolveGapData $payload, ?IdempotencyKeyData $idempotency, ?Proposal $proposal): array
    {
        // The creator's role can change while this call waits for its locks.
        $actor = $this->access->actor($original->key, $original->keyPerimeter, ApiKeyScopeEnum::BrainReviewWrite);
        $organisationId = $actor->key->organisation_id;

        if ($idempotency !== null) {
            (new GapResolution)->forceFill([
                'organisation_id' => $organisationId,
                'api_key_id' => $actor->key->id,
                'idempotency_key' => $idempotency->key,
                'idempotency_fingerprint' => $idempotency->fingerprint,
                'outcome' => $payload->outcome,
                'gap_report_ids' => $payload->gapIds,
                'proposal_id' => $proposal?->id,
            ])->save();
        }

        $this->gaps->visible($actor, $payload->gapIds);
        $openGaps = GapReport::query()->useWritePdo()->where('organisation_id', $organisationId)->whereKey($payload->gapIds)
            ->orderBy('id')->lockForUpdate()->get()->where('status', GapReportStatusEnum::Open);
        if ($openGaps->count() !== count($payload->gapIds)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A gap is not open in your perimeter. List them with instituta_gaps.');
        }

        $hiddenDraftIds = $this->hiddenOpenDrafts($actor, $payload->gapIds);
        $this->assertCanAnswer($payload, $actor);

        $area = $proposal === null ? null : $this->attachEvidence($actor, $payload, $proposal);

        // The new result replaces earlier ones, except a waiting draft this caller cannot read.
        GapTriage::query()->whereIn('gap_report_id', $payload->gapIds)
            ->where(static fn (Builder $results) => $results->whereNull('proposal_id')->orWhereNotIn('proposal_id', $hiddenDraftIds))->delete();
        foreach ($payload->gapIds as $gapId) {
            (new GapTriage)->forceFill([
                'organisation_id' => $organisationId,
                'gap_report_id' => $gapId,
                'outcome' => $payload->outcome,
                'missing' => $payload->missing,
                'could_answer_principal_id' => $payload->couldAnswerPrincipalId,
                'could_answer_role' => $payload->couldAnswerRole,
                'proposal_id' => $proposal?->id,
                'area' => $area,
                'principal_id' => $actor->keyPerimeter->principalId,
                'api_key_id' => $actor->key->id,
                'created_by_user_id' => $actor->person->id,
            ])->save();
        }

        return $this->result($payload->outcome, $payload->gapIds, $proposal);
    }

    /**
     * Refuses a second draft for a gap. A draft the caller cannot read does not count and is
     * returned instead, so the gap behaves for this caller exactly like one without a draft.
     *
     * @param  list<string>  $gapIds
     * @return list<string>
     *
     * @throws ContractException
     */
    private function hiddenOpenDrafts(McpReviewActorData $actor, array $gapIds): array
    {
        $results = GapTriage::query()->useWritePdo()->whereIn('gap_report_id', $gapIds)->orderBy('id')->lockForUpdate()->get();
        $proposalIds = array_values(array_unique(array_filter($results->map(static fn (GapTriage $triage): ?string => $triage->proposal_id)->all())));
        $openIds = array_values(Proposal::query()->useWritePdo()->whereKey($proposalIds)->orderBy('id')->sharedLock()->get(['id', 'status'])
            ->where('status', ProposalStatusEnum::Open)->map(static fn (Proposal $proposal): string => $proposal->id)->all());
        $visibleIds = $this->access->visibleProposalIds($actor, $openIds);

        if ($visibleIds !== []) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A gap already has a draft waiting for review. Existing proposal: '.$visibleIds[0].'.');
        }

        return $openIds;
    }

    private function assertCanAnswer(#[\SensitiveParameter] ResolveGapData $payload, McpReviewActorData $actor): void
    {
        if ($payload->couldAnswerPrincipalId === null) {
            return;
        }

        $user = Principal::query()->useWritePdo()->active()->where('type', Principal::HUMAN_TYPE)
            ->where('organisation_id', $actor->key->organisation_id)->find($payload->couldAnswerPrincipalId)?->user;
        if ($user?->is_active !== true || $this->credentials->perimeterOf(
            $user, $actor->key->organisation_id, $actor->keyPerimeter->scopeType, $actor->keyPerimeter->scopeId,
        ) === null) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'could_answer_principal_id is not a person with access to this scope.');
        }
    }

    private function attachEvidence(McpReviewActorData $actor, #[\SensitiveParameter] ResolveGapData $payload, Proposal $proposal): string
    {
        assert($payload->change !== null);
        $source = Source::query()->useWritePdo()->findOrFail($proposal->source_id);
        $target = $this->drafts->target($actor, $payload->change);
        $area = $target->area ?? $proposal->area ?? 'inbox';
        $this->assertBelowDraftLimits($actor, $area);
        $this->drafts->assertDestination($source, $payload->change);
        $this->drafts->assertNotGoverning($target, $payload->change);

        foreach ($this->drafts->citations($actor, $payload->citations, $proposal, $source, $target) as $citation) {
            $citation->forceFill(['proposal_id' => $proposal->id])->save();
        }
        $this->storeDependencies($proposal, array_values(array_unique(array_column($payload->citations, 'item_id'))));

        return $area;
    }

    /**
     * A person has one limit per area across all their keys, so it counts their own drafts even where
     * this key cannot read them. Drafts of other people count only when the caller reads them.
     *
     * @throws ContractException
     */
    private function assertBelowDraftLimits(McpReviewActorData $actor, string $area): void
    {
        // The stored proposal is not counted yet: its triage rows are written after these checks.
        $open = Proposal::query()->useWritePdo()->where('organisation_id', $actor->key->organisation_id)->where('status', ProposalStatusEnum::Open);
        $visible = Proposal::query()->useWritePdo()->visibleIn($actor->keyPerimeter)->where('status', ProposalStatusEnum::Open);
        $madeFromGaps = GapTriage::query()->selectRaw('1')->whereColumn('gap_triages.proposal_id', 'proposals.id');

        if ($open->whereExists((clone $madeFromGaps)->where('created_by_user_id', $actor->person->id)->where('gap_triages.area', $area))->count() >= self::MAX_OPEN_DRAFTS_PER_CREATOR_AND_AREA
            || $visible->whereExists($madeFromGaps)->count() >= self::MAX_OPEN_DRAFTS_PER_ORGANISATION) {
            throw new ContractException(ContractErrorCodeEnum::RateLimited, 'Too many gap drafts are waiting for review. Ask a reviewer to decide some first.');
        }
    }

    /**
     * Stores the cited items and the sources their own text came from, so a read never follows a
     * chain. The mutex keeps a cited item from gaining a source meanwhile.
     *
     * @param  list<string>  $citedIds
     */
    private function storeDependencies(Proposal $proposal, array $citedIds): void
    {
        $inheritedIds = EvidenceDependency::query()->useWritePdo()->whereIn('derived_item_id', $citedIds)->whereNotIn('cited_item_id', $citedIds)
            ->distinct()->limit(self::MAX_SOURCES + 1)->get(['cited_item_id'])->map(static fn (EvidenceDependency $source): string => $source->cited_item_id)->all();
        if (count($citedIds) + count($inheritedIds) > self::MAX_SOURCES) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The cited items draw on too many sources. Cite the original documents.');
        }

        foreach ([...array_fill_keys($inheritedIds, false), ...array_fill_keys($citedIds, true)] as $itemId => $isDirect) {
            (new EvidenceDependency)->forceFill([
                'organisation_id' => $proposal->organisation_id, 'proposal_id' => $proposal->id, 'cited_item_id' => $itemId, 'is_direct' => $isDirect,
            ])->save();
        }
    }

    /**
     * The current state of the first result, never more than the credential can still read.
     *
     * @param  Closure(GapResult): void  $audit
     * @return GapResult|null
     */
    private function replay(McpReviewActorData $actor, IdempotencyKeyData $idempotency, Closure $audit): ?array
    {
        $resolution = GapResolution::query()->useWritePdo()->where('api_key_id', $actor->key->id)->where('idempotency_key', $idempotency->key)->first();
        if ($resolution === null) {
            return null;
        }

        if (! hash_equals($resolution->idempotency_fingerprint, $idempotency->fingerprint)) {
            throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different request.');
        }

        assert($resolution->gap_report_ids !== []);
        $this->gaps->visible($actor, $resolution->gap_report_ids);
        $proposal = null;
        if ($resolution->outcome === GapTriageOutcomeEnum::Draft) {
            $visible = $resolution->proposal_id === null ? [] : $this->access->visibleProposalIds($actor, [$resolution->proposal_id]);
            $proposal = ($visible === [] ? null : Proposal::query()->useWritePdo()->find($visible[0]))
                ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The draft is no longer available in your perimeter.');
        }

        $result = $this->result($resolution->outcome, $resolution->gap_report_ids, $proposal);
        $this->contractCalls->record(self::TOOL, $actor->keyPerimeter, $actor->key, $proposal === null ? $resolution->gap_report_ids : [$proposal->id]);
        $audit($result);

        return $result;
    }

    /**
     * @param  list<string>  $gapIds
     * @return GapResult
     */
    private function result(GapTriageOutcomeEnum $outcome, array $gapIds, ?Proposal $proposal): array
    {
        return [
            'outcome' => $outcome->value,
            'gap_ids' => $gapIds,
            ...($proposal === null ? [] : [
                'proposal_id' => $proposal->id,
                'status' => $proposal->status->value,
                'review_url' => route('review.proposals.show', $proposal),
                'routing_reason' => ProposeBrainChangeAction::GAP_DRAFT_REQUIRES_REVIEW,
            ]),
        ];
    }
}
