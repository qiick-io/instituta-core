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
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\ProposalResolvedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\ContractAuditService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\ProposalQueryService;
use InvalidArgumentException;
use Qiick\Access\SuperAdminMutex;

/**
 * Accepts or rejects an open proposal inside the caller's perimeter.
 *
 * Accept queues git / GitHub PR materialisation (#53); never writes the index here.
 *
 * MCP credentials cannot decide proposals. REST keys cannot accept proposals they or their
 * principals opened. Agent and service keys can accept over REST only when the install allows
 * it. Signed-in reviewers can decide in the web UI.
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
        ?ApiKey $apiKey,
        Proposal $proposal,
        UpdateProposalStatusData $payload,
        string $surface,
        ?User $actor = null,
    ): Proposal {
        if ($surface === 'mcp') {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Proposal decisions require a human review surface.');
        }

        if ($perimeter->role === RoleEnum::Guest) {
            throw new ContractException(ContractErrorCodeEnum::GuestRefused, 'Guests cannot accept or reject proposals.');
        }

        if ($proposal->scope_type !== $perimeter->scopeType || $proposal->scope_id !== $perimeter->scopeId) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal is outside the key perimeter.');
        }

        if (! in_array($payload->status, [ProposalStatusEnum::Accepted, ProposalStatusEnum::Rejected], true)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Status must be accepted or rejected.');
        }

        $connection = $proposal->getConnection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        $proposal = $connection->transaction(function () use ($connection, $perimeter, $apiKey, $proposal, $payload): Proposal {
            SuperAdminMutex::acquire($connection);
            $stored = app(ProposalQueryService::class)->forDecision($perimeter)->find($proposal->id);

            if ($stored === null) {
                throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Proposal is outside the key perimeter.');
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

                if ($apiKey instanceof ApiKey) {
                    $this->assertKeyMayAccept($apiKey, $stored);
                }

                $attributes['materialisation_status'] = ProposalMaterialisationStatusEnum::Pending;
                $attributes['materialisation_error'] = null;
            }

            $stored->forceFill($attributes)->save();

            return $stored;
        });

        $this->audit->record(
            toolOrEndpoint: match ($surface) {
                'web' => 'PATCH /review/proposals/{id}',
                default => 'PATCH /proposals/{id}',
            },
            perimeter: $perimeter,
            apiKey: $apiKey,
            itemIds: [$proposal->id],
        );

        $causer = $actor;
        if ($causer === null && $apiKey !== null) {
            $apiKey->loadMissing('principal.user');
            $causer = $apiKey->principal?->user;
        }

        $properties = [
            'organisation_id' => $proposal->organisation_id,
            'proposal_id' => $proposal->id,
            'status' => $payload->status->value,
        ];

        if ($payload->status === ProposalStatusEnum::Accepted) {
            $this->activity->proposalAccepted($proposal, $causer, $properties);
            MaterialiseProposalJob::dispatch($proposal->id);
        } else {
            $this->activity->proposalRejected($proposal, $causer, $properties);
        }

        app(NotifyOrganisationUsersService::class)->notifyAboutProposal(
            $proposal,
            new ProposalResolvedNotification($proposal, $payload->status),
        );

        return $proposal->refresh();
    }

    /**
     * @throws InvalidArgumentException When the key may not accept this proposal.
     */
    private function assertKeyMayAccept(ApiKey $apiKey, Proposal $proposal): void
    {
        if ($proposal->api_key_id === $apiKey->id || $proposal->proposed_by_principal_id === $apiKey->owner_principal_id) {
            throw new ContractException(ContractErrorCodeEnum::SelfAcceptRefused, 'A proposal cannot be accepted by the key or principal that opened it.');
        }

        $apiKey->loadMissing('principal');
        $isPersonKey = $apiKey->principal?->type === PrincipalTypeEnum::Person;

        // Accepting is a human decision: agent and service keys may only reject (#197).
        if (! $isPersonKey) {
            throw new ContractException(ContractErrorCodeEnum::AgentAcceptRefused, 'Agent and service keys cannot accept proposals; a person must accept them.');
        }
    }
}
