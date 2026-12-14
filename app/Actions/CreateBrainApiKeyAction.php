<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Data\BrainGrantData;
use App\Data\CreateBrainApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;

/**
 * Issues an API key from the Keys page (#201), in the owner's current scope.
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

        return DB::transaction(function () use ($owner, $perimeter, $data, $createdBy, $organisationId): array {
            $principal = $owner;

            if ($data->agentName !== null) {
                // The agent's grant never reaches past the owner's areas and folders (#334).
                $agentAreas = BrainGrantData::narrowAreas($perimeter->areas, $data->areas);
                $agentPathPrefixes = BrainGrantData::narrowPathPrefixes($perimeter->pathPrefixes, $data->pathPrefixes);

                if ($agentAreas === null || $agentPathPrefixes === null) {
                    throw new InvalidArgumentException('The key\'s areas or folders are outside your access.');
                }

                $storedOwner = AccessPrincipal::query()->findOrFail($owner->id);
                $agent = $this->principals->createService(PrincipalTypeEnum::Agent->value, $organisationId, $data->agentName, $storedOwner, $createdBy);
                $principal = Principal::query()->findOrFail($agent->id);
                $this->governance->provision(fn () => $this->writeGrant->execute(
                    GrantSubjectEnum::Principal, $principal->id, $organisationId,
                    new BrainGrantData($perimeter->scopeId, $perimeter->scopeType, $data->role, $data->maxVisibility, $agentAreas, $agentPathPrefixes),
                    isProvisioning: true,
                ));
            }

            $scopes = $data->canWrite
                ? [ApiKeyScopeEnum::BrainWrite->value]
                : [ApiKeyScopeEnum::BrainRead->value];

            if ($data->sourcesScope !== null) {
                $scopes[] = $data->sourcesScope->value;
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
                areas: $data->areas,
                pathPrefixes: $data->pathPrefixes,
            );
        });
    }
}
