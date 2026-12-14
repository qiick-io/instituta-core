<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Data\UpdateProposalStatusData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\ProposalResolvedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\ContractAuditService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\ProposalQueryService;
use Qiick\Access\SuperAdminMutex;

/**
 * Accepts or rejects an open proposal inside the caller's perimeter.
 *
 * Accept queues git / GitHub PR materialisation (#53); never writes the index here.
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
        if ($perimeter->principalType !== PrincipalTypeEnum::Person || $perimeter->credentialId !== null
            || $perimeter->isAgentRequest || request()->bearerToken() !== null || auth('web')->id() !== $actor->id) {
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

        $connection = $proposal->getConnection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        $proposal = $connection->transaction(function () use ($connection, $perimeter, $proposal, $payload, $actor): Proposal {
            SuperAdminMutex::acquire($connection);

            if (! $actor->principals()->useWritePdo()->active()->whereKey($perimeter->principalId)->where('type', Principal::HUMAN_TYPE)->exists()) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a signed-in reviewer.');
            }

            $stored = app(ProposalQueryService::class)->forDecision($perimeter)->find($proposal->id);

            if ($stored === null) {
                throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal is outside your perimeter.');
            }

            if ($stored->status !== ProposalStatusEnum::Open) {
                throw new ContractException(ContractErrorCodeEnum::ProposalNotOpen, 'Only open proposals can change status.');
            }

            if ($stored->source()->where('provider', SourceProviderEnum::Native)->exists()) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Native proposal decisions are unavailable until native publishing is enabled.');
            }

            $attributes = ['status' => $payload->status, 'decision_note' => $payload->note];

            if ($payload->status === ProposalStatusEnum::Accepted) {
                if ($stored->source_id === null) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Reopen this proposal with an explicit source_id before accepting it.');
                }

                $attributes['materialisation_status'] = ProposalMaterialisationStatusEnum::Pending;
                $attributes['materialisation_error'] = null;
            }

            $stored->forceFill($attributes)->save();

            return $stored;
        });

        $this->audit->record(
            toolOrEndpoint: 'PATCH /review/proposals/{id}',
            perimeter: $perimeter,
            apiKey: null,
            itemIds: [$proposal->id],
        );

        $properties = [
            'organisation_id' => $proposal->organisation_id,
            'proposal_id' => $proposal->id,
            'status' => $payload->status->value,
        ];

        if ($payload->status === ProposalStatusEnum::Accepted) {
            $this->activity->proposalAccepted($proposal, $actor, $properties);
            MaterialiseProposalJob::dispatch($proposal->id);
        } else {
            $this->activity->proposalRejected($proposal, $actor, $properties);
        }

        app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
            $proposal,
            new ProposalResolvedNotification($proposal, $payload->status),
        );

        return $proposal->refresh();
    }
}
