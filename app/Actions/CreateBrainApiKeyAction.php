<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Data\BrainGrantData;
use App\Data\CreateBrainApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\BrainRequestScopeService;
use InvalidArgumentException;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;

/**
 * Issues an API key from the Keys page (#201), in the owner's chosen scope.
 *
 * A key for "me" belongs to the owner's person principal. A key for an agent creates the agent
 * principal (owned by the person) and its grant in the same scope first, so the key's
 * perimeter never exceeds what the owner granted. Everything else — write scope rules,
 * hashing, the one-time secret — is {@see CreateApiKeyAction}, the same as the CLI.
 *
 * @throws InvalidArgumentException When the key would exceed the owner's role.
 */
final class CreateBrainApiKeyAction
{
    public function __construct(
        private readonly CreateApiKeyAction $createApiKey,
        private readonly WriteBrainGrantAction $writeGrant,
        private readonly BrainGrantGovernanceService $governance,
        private readonly PrincipalDirectoryContract $principals,
        private readonly BrainRequestScopeService $perimeters,
    ) {}

    /**
     * @return array{key: ApiKey, plain: string}
     */
    public function execute(Principal $owner, PerimeterData $perimeter, CreateBrainApiKeyData $data, ?User $createdBy = null): array
    {
        $organisationId = $owner->organisation_id;

        if ($perimeter->role !== RoleEnum::Owner || $organisationId === null) {
            throw new InvalidArgumentException('Only owners can create API keys.');
        }

        $connection = $owner->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($connection, $owner, $perimeter, $data, $createdBy, $organisationId): array {
            // Recheck the grant under the same mutex used by credential and grant writers.
            AccessAuthorityLockService::acquire($connection, shouldAdvance: false);
            $perimeter = $this->perimeters->forScope($owner, $perimeter->scopeType, $perimeter->scopeId);

            if ($perimeter?->role !== RoleEnum::Owner) {
                throw new ApiKeyScopeException(__('You cannot create API keys in this scope. Choose a scope you own.'), 'scope_id');
            }

            // Both the agent and personal key must fit the issuing owner grant.
            $areas = BrainGrantData::narrowAreas($perimeter->areas, $data->areas);
            $pathPrefixes = BrainGrantData::narrowPathPrefixes($perimeter->pathPrefixes, $data->pathPrefixes);

            if ($areas === null) {
                throw new ApiKeyScopeException(__('Choose areas available in this scope.'), 'areas');
            }

            if ($pathPrefixes === null) {
                throw new ApiKeyScopeException(__('Choose a folder available in this scope.'), 'path_prefix');
            }

            if ($data->maxVisibility !== $perimeter->maxVisibility
                && ! in_array($data->maxVisibility, $perimeter->maxVisibility->widerLevels(), true)) {
                throw new ApiKeyScopeException(__('Choose a visibility level you can grant in this scope.'), 'max_visibility');
            }

            $principal = $owner;
            if ($data->agentName !== null) {
                $storedOwner = AccessPrincipal::query()->findOrFail($owner->id);
                $agent = $this->principals->createService(PrincipalTypeEnum::Agent->value, $organisationId, $data->agentName, $storedOwner, $createdBy);
                $principal = Principal::query()->findOrFail($agent->id);
                $this->governance->provision(fn () => $this->writeGrant->execute(
                    GrantSubjectEnum::Principal, $principal->id, $organisationId,
                    new BrainGrantData($perimeter->scopeId, $perimeter->scopeType, $data->role, $data->maxVisibility, $areas, $pathPrefixes),
                    isProvisioning: true,
                ));
            }

            $scopes = $data->canWrite
                ? [ApiKeyScopeEnum::BrainWrite->value]
                : [ApiKeyScopeEnum::BrainRead->value];

            if ($data->sourcesScope !== null) {
                $scopes[] = $data->sourcesScope->value;
            }
            if ($data->reviewScope !== null) {
                $scopes[] = $data->reviewScope->value;
            }
            if ($data->adminScope !== null) {
                $scopes[] = $data->adminScope->value;
            }
            if ($data->canPublish) {
                $scopes[] = ApiKeyScopeEnum::BrainPublish->value;
            }
            if ($data->canDelete) {
                $scopes[] = ApiKeyScopeEnum::BrainDelete->value;
            }

            return $this->createApiKey->execute(
                principal: $principal,
                name: $data->name,
                scopeType: $perimeter->scopeType,
                scopeId: $perimeter->scopeId,
                role: $data->role,
                maxVisibility: $data->maxVisibility,
                scopes: $scopes,
                ipAllowlist: $data->ipAllowlist,
                rateLimitPerMinute: $data->rateLimitPerMinute,
                expiresAt: $data->expiresAt,
                createdBy: $createdBy,
                areas: $areas,
                pathPrefixes: $pathPrefixes,
                isOwnerGrantRequired: $data->agentName === null,
            );
        });
    }
}
