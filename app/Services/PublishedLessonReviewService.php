<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\Proposal;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;

/** Opens a published lesson for one human decision, under the lock that publications take. */
final readonly class PublishedLessonReviewService
{
    public function __construct(
        private ProposalQueryService $proposals,
        private BrainPerimeterQueryService $perimeters,
        private AgentLessonService $lessons,
        private CredentialLockService $credentials,
    ) {}

    /** @param Closure(Proposal, AgentLesson): void $decide */
    public function decide(PerimeterData $perimeter, string $proposalId, Closure $decide): void
    {
        if ($perimeter->role === RoleEnum::Guest || $perimeter->principalType !== PrincipalTypeEnum::Person
            || $perimeter->credentialId !== null || $perimeter->isAgentRequest) {
            throw new AuthorizationException;
        }

        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $connection->transaction(function () use ($connection, $perimeter, $proposalId, $decide): void {
            AccessAuthorityLockService::acquire($connection);
            // The decision writes rows that reference the reviewer. Lock it before the organisation (CredentialLockService).
            $this->credentials->share($perimeter->principalId, null);
            $proposal = $this->proposals->forDecision($perimeter, [$proposalId])->findOrFail($proposalId);
            $canReview = $this->perimeters->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW, recordIds: [$proposalId])->exists();
            if (! $canReview || ! AgentLessonService::isReservedPath($proposal->path)
                || ! $proposal->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists()) {
                throw new AuthorizationException;
            }

            $lesson = $this->lessons->forProposal($proposal);
            if (! $lesson?->isPublishedBy($proposal) || $this->lessons->isEnded($lesson)) {
                throw new AuthorizationException;
            }

            $decide($proposal, $lesson);
        });
    }
}
