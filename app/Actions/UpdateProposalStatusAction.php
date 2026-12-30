<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Data\UpdateProposalStatusData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Jobs\MaterialiseProposalJob;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\Source;
use App\Models\User;
use App\Notifications\ProposalResolvedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonService;
use App\Services\ContractAuditService;
use App\Services\CredentialLockService;
use App\Services\GapDraftPolicyService;
use App\Services\NativePublishingPolicyService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalQueryService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;

/**
 * Accepts or rejects an open proposal inside the caller's perimeter.
 *
 * Acceptance queues Git materialisation or publishes a native revision.
 *
 * Decisions require a signed-in reviewer and a live human principal.
 *
 * @side-effect Updates Proposal status, audits the attempt, logs accepted/rejected (no body), may dispatch MaterialiseProposalJob.
 */
final class UpdateProposalStatusAction
{
    public function __construct(
        private readonly ContractAuditService $audit = new ContractAuditService,
        private readonly ActivityEventLoggerService $activity = new ActivityEventLoggerService,
    ) {}

    public function execute(
        PerimeterData $perimeter,
        Proposal $proposal,
        UpdateProposalStatusData $payload,
        User $actor,
    ): Proposal {
        if (request()->bearerToken() !== null || auth('web')->id() !== $actor->id) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a signed-in reviewer.');
        }

        return $this->decide($perimeter, $proposal, $payload, $actor, isConfirmedReview: false);
    }

    /** The worker holds the set and entry locks and has revalidated the stored decision. */
    public function executeConfirmedReview(ReviewDecisionSet $set, ReviewDecisionEntry $entry, PerimeterData $perimeter, Proposal $proposal, UpdateProposalStatusData $payload, User $actor): Proposal
    {
        $status = $entry->decision === ReviewDecisionEnum::Approve ? ProposalStatusEnum::Accepted : ProposalStatusEnum::Rejected;
        if ($set->state !== ReviewDecisionSetStateEnum::Processing || $set->confirmed_at === null || $set->user_id !== $actor->id
            || $entry->review_decision_set_id !== $set->id || $entry->result !== null || $entry->proposal_id !== $proposal->id
            || $entry->decision === ReviewDecisionEnum::Dismiss || $payload->status !== $status
            || ! array_key_exists($entry->id, $set->confirmation ?? [])) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require confirmation by the reviewer.');
        }

        return $this->decide($perimeter, $proposal, $payload, $actor, isConfirmedReview: true);
    }

    private function decide(PerimeterData $perimeter, Proposal $proposal, UpdateProposalStatusData $payload, User $actor, bool $isConfirmedReview): Proposal
    {
        if ($perimeter->principalType !== PrincipalTypeEnum::Person || $perimeter->credentialId !== null || $perimeter->isAgentRequest) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a signed-in reviewer.');
        }

        if ($perimeter->role === RoleEnum::Guest) {
            throw new ContractException(ContractErrorCodeEnum::GuestRefused, 'Guests cannot accept or reject proposals.');
        }

        if ($proposal->scope_type !== $perimeter->scopeType || $proposal->scope_id !== $perimeter->scopeId) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal is outside your perimeter.');
        }

        if (! in_array($payload->status, [ProposalStatusEnum::Accepted, ProposalStatusEnum::Rejected], true)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Status must be accepted or rejected.');
        }

        // Every decision stores its note, also for a repository proposal.
        app(ProposalContentScreeningService::class)->assertNoInlineCredentials([(string) $payload->note]);

        $connection = $proposal->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $proposal = $connection->transaction(function () use ($connection, $perimeter, $proposal, $payload, $actor, $isConfirmedReview): Proposal {
            // shortcut: the global lock serializes publications until laravel-access supports a scoped organisation fence.
            AccessAuthorityLockService::acquire($connection);

            if (! User::query()->useWritePdo()->whereKey($actor->id)->where('is_active', true)->exists()
                || ! $actor->principals()->useWritePdo()->active()->whereKey($perimeter->principalId)->where('type', Principal::HUMAN_TYPE)->exists()) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a signed-in reviewer.');
            }

            $stored = app(ProposalQueryService::class)->forDecision($perimeter, [$proposal->id])->find($proposal->id);

            if ($stored === null) {
                throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal is outside your perimeter.');
            }

            if ($stored->status !== ProposalStatusEnum::Open) {
                throw new ContractException(ContractErrorCodeEnum::ProposalNotOpen, 'Only open proposals can change status.');
            }

            if ($stored->source()->where('provider', SourceProviderEnum::Native)->exists()) {
                return $this->decideNative($perimeter, $stored, $payload, $actor, $isConfirmedReview);
            }

            app(CredentialLockService::class)->share($perimeter->principalId, null);
            // The organisation before the proposal, as in every writer (CredentialLockService). The
            // audit and gap rows written below reference it, so taking it last could deadlock.
            Organisation::query()->lockForUpdate()->findOrFail($stored->organisation_id);
            $attributes = ['status' => $payload->status, 'decision_note' => $payload->note];

            if ($payload->status === ProposalStatusEnum::Accepted) {
                app(GapDraftPolicyService::class)->assertTargetNotGoverning($stored);
                if ($stored->source_id === null) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Reopen this proposal with an explicit source_id before accepting it.');
                }

                $attributes['materialisation_status'] = ProposalMaterialisationStatusEnum::Pending;
                $attributes['materialisation_error'] = null;
            }

            $stored->forceFill($attributes)->save();
            $this->recordDecision($perimeter, $actor, $stored);

            return $stored;
        });

        if ($proposal->materialisation_status === ProposalMaterialisationStatusEnum::Pending) {
            // A confirmed set decides inside its own transaction: a worker must not start before it commits.
            MaterialiseProposalJob::dispatch($proposal->id)->afterCommit();
        }

        DB::afterCommit(static fn () => rescue(static fn () => app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
            $proposal,
            new ProposalResolvedNotification($proposal, $payload->status),
        )));

        return $proposal->refresh();
    }

    private function recordDecision(PerimeterData $perimeter, User $actor, Proposal ...$proposals): void
    {
        $this->audit->record(
            toolOrEndpoint: 'PATCH /review/proposals/{id}',
            perimeter: $perimeter,
            apiKey: null,
            itemIds: array_values(array_map(static fn (Proposal $proposal): string => $proposal->id, $proposals)),
        );

        foreach ($proposals as $proposal) {
            app(SettleGapDraftAction::class)->execute($proposal, $actor);
            $properties = [
                'organisation_id' => $proposal->organisation_id,
                'proposal_id' => $proposal->id,
                'status' => $proposal->status->value,
                'revision_id' => $proposal->item_revision_id,
            ];

            if ($proposal->status === ProposalStatusEnum::Accepted) {
                $this->activity->proposalAccepted($proposal, $actor, $properties);
            } else {
                $this->activity->proposalRejected($proposal, $actor, $properties);
            }
        }
    }

    private function decideNative(PerimeterData $perimeter, Proposal $proposal, UpdateProposalStatusData $decision, User $actor, bool $isConfirmedReview): Proposal
    {
        $policy = app(NativePublishingPolicyService::class);
        app(ProposalContentScreeningService::class)->assertSafe([$decision->note]);
        $isAccepting = $decision->status === ProposalStatusEnum::Accepted;
        $key = $proposal->apiKey()->useWritePdo()->first();
        if ($isAccepting) {
            $lockedKey = $policy->lockProposer($proposal, $perimeter->principalId);
        } else {
            $lockedKey = $key;
            app(CredentialLockService::class)->share($perimeter->principalId, null);
        }
        Organisation::query()->lockForUpdate()->findOrFail($proposal->organisation_id);
        $source = Source::query()->where('organisation_id', $proposal->organisation_id)->lockForUpdate()->findOrFail($proposal->source_id);

        $documents = $proposal->batch_id === null
            ? collect([$proposal])
            : app(ProposalQueryService::class)->batchDocuments($perimeter, $proposal);
        if ($documents === null) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'The proposal is outside your perimeter.');
        }

        $batch = $proposal->batch_id === null ? null : DB::table('proposal_batches')
            ->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)->where('id', $proposal->batch_id);
        if ($isAccepting && $batch !== null && ! (clone $batch)->where('status', ProposalStatusEnum::Open->value)->where('expires_at', '>', now())->exists()) {
            throw new ContractException(ContractErrorCodeEnum::ProposalNotOpen, 'This batch has expired. Submit it again for review.');
        }

        foreach ($documents as $document) {
            $this->decideNativeDocument($perimeter, $document, $decision, $actor, $source, $lockedKey, $isConfirmedReview);
        }
        $this->recordDecision($perimeter, $actor, ...$documents->values()->all());
        $batch?->update(['status' => $decision->status->value, 'updated_at' => now()]);

        return $proposal->refresh();
    }

    private function decideNativeDocument(PerimeterData $perimeter, Proposal $document, UpdateProposalStatusData $decision, User $actor, Source $source, ?ApiKey $key, bool $isConfirmedReview): void
    {
        if ($document->status !== ProposalStatusEnum::Open) {
            throw new ContractException(ContractErrorCodeEnum::ProposalNotOpen, 'Only open proposals can change status.');
        }

        if (AgentLessonService::isReservedPath($document->path) && ! $isConfirmedReview && ! app(InstitutaStepUpService::class)->allowsBrowserSession(request())) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a signed-in reviewer.');
        }

        $policy = app(NativePublishingPolicyService::class);
        $lesson = $document->action === ProposalActionEnum::Create && AgentLessonService::isReservedPath($document->path)
            ? app(AgentLessonService::class)->forProposal($document)
            : null;
        $this->assertCanReadLesson($perimeter, $document, $source, $lesson, $decision);
        if ($decision->status === ProposalStatusEnum::Accepted) {
            $current = $policy->currentItem($document, $source);
            $author = $policy->author($document, $source, $current, $key);
            $policy->assertReviewer($perimeter, $actor, $document, $source, $current, $author['person']->id, true, lesson: $lesson);
            app(PublishNativeProposalAction::class)->execute(
                $document, $source, $current, $perimeter->principalId, $decision->note,
                lessonReviewHash: $decision->lessonReviewHash, reviewerPerimeter: $perimeter, isLessonRemovingCheck: $decision->isLessonRemovingCheck,
                isConfirmedReview: $isConfirmedReview,
            );
            $this->recordReviewTime($lesson, $decision);

            return;
        }

        $authorUserId = $key === null ? $document->proposedByPrincipal?->user_id : $key->created_by;
        $policy->assertReviewer($perimeter, $actor, $document, $source, null, $authorUserId, false);
        if ($decision->repeatedLessonId !== null) {
            app(AgentLessonCaseService::class)->countDraft($perimeter, $lesson, $decision->repeatedLessonId);
        }
        $document->forceFill([
            'status' => ProposalStatusEnum::Rejected,
            'decided_by_principal_id' => $perimeter->principalId,
            'decided_at' => now(),
            'decision_note' => $decision->note,
            'body' => null,
            'replay_hash' => null,
        ])->save();
        if (AgentLessonService::isReservedPath($document->path)) {
            $draft = $document->action === ProposalActionEnum::Create ? $lesson : app(AgentLessonService::class)->forProposal($document);
            $draft?->delete();
        }
        $this->recordReviewTime($lesson, $decision);
    }

    /** Nobody decides on lesson text they may not read. Once its task record is gone, it can only be discarded. */
    private function assertCanReadLesson(PerimeterData $perimeter, Proposal $document, Source $source, ?AgentLesson $draft, UpdateProposalStatusData $decision): void
    {
        $lessons = app(AgentLessonService::class);
        $lesson = $draft ?? ($document->action === ProposalActionEnum::Delete
            ? $lessons->forRevision($document->organisation_id, $source->id, $document->stable_key, $document->base_revision_id)
            : null);
        if ($lesson === null || $lessons->isReadable($perimeter, $lesson)) {
            return;
        }

        $isApproval = $draft !== null && $decision->status === ProposalStatusEnum::Accepted;
        if ($isApproval || ! $lessons->isOriginGone($lesson)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Deciding on this lesson requires access to its task record.');
        }
    }

    /** Keep the effort per product. The row must not identify the lesson or its reviewer. */
    private function recordReviewTime(?AgentLesson $lesson, UpdateProposalStatusData $decision): void
    {
        if ($lesson === null) {
            return;
        }

        DB::table('agent_lesson_review_times')->insert([
            'product_id' => $lesson->product_id,
            'draft_signal' => $lesson->draft_signal?->value,
            'is_grouped' => $lesson->was_grouped || ($decision->lessonReviewTime->isGrouped ?? false),
            'is_approved' => $decision->status === ProposalStatusEnum::Accepted,
            'seconds' => $decision->lessonReviewTime?->seconds,
            'reviewed_on' => now('UTC')->toDateString(),
        ]);
        // The last draft of a group has nothing left beside it, but it was still read with the others.
        $similarProposalIds = $decision->lessonReviewTime->similarProposalIds ?? [];
        if ($similarProposalIds !== []) {
            AgentLesson::query()->where('product_id', $lesson->product_id)
                ->whereIn('proposal_id', $similarProposalIds)->update(['was_grouped' => true]);
        }
    }
}
