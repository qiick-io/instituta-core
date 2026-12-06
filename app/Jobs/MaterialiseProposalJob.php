<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\MaterialiseProposalAction;
use App\Enums\ProposalStatusEnum;
use App\Jobs\Middleware\SetPermissionsTeamJobMiddleware;
use App\Models\Proposal;
use App\Services\MaterialiseProposalService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Queues git / GitHub PR materialisation for an accepted proposal.
 */
final class MaterialiseProposalJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const int LOCK_SECONDS = 600;

    /** A worker can stop after publishing a branch or PR but before saving the outcome. */
    public int $tries = 1;

    public int $uniqueFor = self::LOCK_SECONDS;

    /** Existing queue payloads start at attempt zero. */
    public int $materialisationAttempt = 0;

    public function __construct(
        public readonly string $proposalId,
        int $materialisationAttempt = 0,
    ) {
        $this->materialisationAttempt = $materialisationAttempt;
    }

    public function uniqueId(): string
    {
        return $this->materialisationAttempt === 0
            ? $this->proposalId
            : $this->proposalId.':'.$this->materialisationAttempt;
    }

    /**
     * @return list<class-string|WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            SetPermissionsTeamJobMiddleware::class,
            (new WithoutOverlapping($this->uniqueId()))->expireAfter(self::LOCK_SECONDS)->dontRelease(),
        ];
    }

    public function organisationIdForPermissions(): ?string
    {
        $organisationId = Proposal::query()->whereKey($this->proposalId)->value('organisation_id');

        return is_string($organisationId) && $organisationId !== '' ? $organisationId : null;
    }

    public function handle(MaterialiseProposalAction $materialise): void
    {
        $proposal = $this->proposalForAttempt();

        if ($proposal === null) {
            return;
        }

        $materialise->execute($proposal);
    }

    /** Covers timeouts and worker failures outside the materialisation pipeline. */
    public function failed(?Throwable $exception): void
    {
        $proposal = $this->proposalForAttempt();

        if ($proposal !== null) {
            app(MaterialiseProposalService::class)->recordFailure($proposal);
        }
    }

    /** A delivery or failure callback can only affect the attempt that queued it. */
    private function proposalForAttempt(): ?Proposal
    {
        return Proposal::query()->useWritePdo()
            ->where('status', ProposalStatusEnum::Accepted)
            ->where('materialisation_attempt', $this->materialisationAttempt)
            ->find($this->proposalId);
    }
}
