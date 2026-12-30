<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\MaterialiseProposalService;
use App\Services\ProposalQueryService;
use Illuminate\Auth\Access\AuthorizationException;
use Qiick\Access\AccessAuthorityLockService;
use Throwable;

/** Schedules a new materialisation attempt without changing the review decision. */
final class RetryProposalMaterialisationAction
{
    public function __construct(
        private readonly ProposalQueryService $proposals,
        private readonly ActivityEventLoggerService $activity,
        private readonly MaterialiseProposalService $materialise,
    ) {}

    public function execute(PerimeterData $perimeter, Proposal $proposal, User $actor, int $failedAttempt): void
    {
        if ($perimeter->role === RoleEnum::Guest) {
            throw new AuthorizationException;
        }

        $connection = $proposal->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $pending = $connection->transaction(function () use ($connection, $perimeter, $proposal, $actor, $failedAttempt): ?Proposal {
            AccessAuthorityLockService::acquire($connection);
            $stored = $this->proposals->forDecision($perimeter, [$proposal->id])->findOrFail($proposal->id);
            if (! $stored->source()->syncable()->exists()) {
                throw new AuthorizationException;
            }

            // An old submission must stay a no-op even if its retry has already failed again.
            $updated = Proposal::query()->whereKey($stored->id)
                ->where('status', ProposalStatusEnum::Accepted)
                ->where('materialisation_status', ProposalMaterialisationStatusEnum::Failed)
                ->where('materialisation_attempt', $failedAttempt)
                ->update([
                    'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
                    'materialisation_error' => null,
                    'materialisation_attempt' => $failedAttempt + 1,
                ]);

            if ($updated !== 1) {
                return null;
            }

            $this->activity->log('brain', 'proposal.materialisation_retried', 'proposal.materialisation_retried', $stored, $actor, [
                'organisation_id' => $stored->organisation_id,
                'proposal_id' => $stored->id,
                'attempt' => $failedAttempt + 1,
            ]);

            return $stored->refresh();
        });

        if ($pending === null) {
            return;
        }

        try {
            MaterialiseProposalJob::dispatch($pending->id, $pending->materialisation_attempt);
        } catch (Throwable $exception) {
            $this->materialise->recordFailure($pending);
            report($exception);
        }
    }
}
