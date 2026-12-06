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

    public function __construct(
        public readonly string $proposalId,
    ) {}

    public function uniqueId(): string
    {
        return $this->proposalId;
    }

    /**
     * @return list<class-string|WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            SetPermissionsTeamJobMiddleware::class,
            (new WithoutOverlapping($this->proposalId))->expireAfter(self::LOCK_SECONDS)->dontRelease(),
        ];
    }

    public function organisationIdForPermissions(): ?string
    {
        $organisationId = Proposal::query()->whereKey($this->proposalId)->value('organisation_id');

        return is_string($organisationId) && $organisationId !== '' ? $organisationId : null;
    }

    public function handle(MaterialiseProposalAction $materialise): void
    {
        $proposal = Proposal::query()->useWritePdo()->find($this->proposalId);

        if ($proposal === null || $proposal->status !== ProposalStatusEnum::Accepted) {
            return;
        }

        $materialise->execute($proposal);
    }

    /** Covers timeouts and worker failures outside the materialisation pipeline. */
    public function failed(?Throwable $exception): void
    {
        $proposal = Proposal::query()->useWritePdo()->find($this->proposalId);

        if ($proposal !== null) {
            app(MaterialiseProposalService::class)->recordFailure($proposal);
        }
    }
}
