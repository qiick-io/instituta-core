<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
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
    ) {}

    public function execute(PerimeterData $perimeter, string $proposalId, User $reviewer, bool $isSuspended): void
    {
        if ($perimeter->role === RoleEnum::Guest || $perimeter->principalType !== PrincipalTypeEnum::Person
            || $perimeter->credentialId !== null || $perimeter->isAgentRequest) {
            throw new AuthorizationException;
        }

        $connection = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        $connection->transaction(function () use ($connection, $perimeter, $proposalId, $reviewer, $isSuspended): void {
            SuperAdminMutex::acquire($connection);
            $proposal = $this->proposals->forDecision($perimeter)->findOrFail($proposalId);
            $canReview = $this->perimeters->restrict(Proposal::query(), $perimeter, BrainResourceRegistryService::REVIEW)
                ->whereKey($proposalId)->exists();
            if (! $canReview || ! AgentLessonService::isReservedPath($proposal->path)
                || ! $proposal->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists()) {
                throw new AuthorizationException;
            }

            $lesson = $this->lessons->forProposal($proposal);
            if (! $lesson?->isPublishedBy($proposal)) {
                throw new AuthorizationException;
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
}
