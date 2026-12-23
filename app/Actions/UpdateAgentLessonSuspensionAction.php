<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalQueryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Qiick\Access\SuperAdminMutex;

/** Changes suspension on a reviewed lesson and records the decision atomically. */
final readonly class UpdateAgentLessonSuspensionAction
{
    public function __construct(
        private ProposalQueryService $proposals,
        private BrainPerimeterQueryService $perimeters,
        private AgentLessonService $lessons,
        private ActivityEventLoggerService $audit,
        private NativePublishingPolicyService $publishing,
    ) {}

    public function execute(PerimeterData $perimeter, string $proposalId, User $reviewer, bool $isSuspended, ?string $reviewHash, ?bool $isRemovingCheck, ?string $note): void
    {
        if ($perimeter->role === RoleEnum::Guest || $perimeter->principalType !== PrincipalTypeEnum::Person
            || $perimeter->credentialId !== null || $perimeter->isAgentRequest) {
            throw new AuthorizationException;
        }

        $connection = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        $connection->transaction(function () use ($connection, $perimeter, $proposalId, $reviewer, $isSuspended, $reviewHash, $isRemovingCheck, $note): void {
            SuperAdminMutex::acquire($connection);
            $proposal = $this->proposals->forDecision($perimeter, [$proposalId])->findOrFail($proposalId);
            $canReview = $this->perimeters->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW, recordIds: [$proposalId])->exists();
            if (! $canReview || ! AgentLessonService::isReservedPath($proposal->path)
                || ! $proposal->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists()) {
                throw new AuthorizationException;
            }

            $lesson = $this->lessons->forProposal($proposal);
            if (! $lesson?->isPublishedBy($proposal)) {
                throw new AuthorizationException;
            }

            if (! $isSuspended && $lesson->suspended_at !== null) {
                $this->approveResume($perimeter, $reviewer, $proposal, $lesson, $reviewHash, $isRemovingCheck, $note);
            }

            $changed = AgentLesson::query()->whereKey($lesson->id)->whereNull('suspended_at', not: ! $isSuspended)
                ->update(['suspended_at' => $isSuspended ? now('UTC') : null]);
            if ($changed === 1) {
                $event = $isSuspended ? 'lesson.recall_suspended' : 'lesson.recall_resumed';
                $this->audit->logDurably('brain', $event, $event, $reviewer, [
                    'organisation_id' => $lesson->organisation_id,
                    'product_id' => $lesson->product_id,
                    'lesson_id' => $lesson->id,
                    'revision_id' => $lesson->native_revision_id,
                ], $proposal);
            }
        });
    }

    /** Re-approve the current revision against the live native review policy. */
    private function approveResume(PerimeterData $perimeter, User $reviewer, Proposal $proposal, AgentLesson $lesson, ?string $reviewHash, ?bool $isRemovingCheck, ?string $note): void
    {
        Organisation::query()->lockForUpdate()->findOrFail($proposal->organisation_id);
        $source = Source::query()->where('organisation_id', $proposal->organisation_id)->lockForUpdate()->findOrFail($proposal->source_id);
        $current = $this->publishing->currentItem($proposal, $source, isReplayingCreate: true);
        if ($current === null || $current->id !== $lesson->item_id || $source->scope_rewrite_id !== null
            || ($current->citation()['revision_id'] ?? null) !== $lesson->native_revision_id) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The lesson revision is no longer available for approval.');
        }

        // The submitting key's issuer remains the author for four-eyes review.
        $authorUserId = $proposal->apiKey()->useWritePdo()->first()?->created_by;
        if ($proposal->getRawOriginal('client_kind') === 'web') {
            $authorUserId = $proposal->proposedByPrincipal()->useWritePdo()->first()?->user_id;
        }
        $this->publishing->assertReviewer($perimeter, $reviewer, $proposal, $source, $current, $authorUserId, true, lesson: $lesson);
        if (! $this->lessons->isReadable($perimeter, $lesson)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Approving this lesson requires access to its task record.');
        }
        $policy = $this->lessons->assertReviewedContent($lesson, $reviewHash, $perimeter, $isRemovingCheck, $note);
        $this->lessons->recordApproval($lesson, $perimeter->principalId, $policy, $note);
    }
}
