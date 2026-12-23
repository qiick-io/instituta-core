<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\PerimeterScopeColumnsService;

/**
 * Authorises the MCP admin tools (#789). The credential covers the whole organisation, and the person
 * who created it owns that organisation now, without area or folder limits, as the client pages require.
 */
final readonly class McpAdminAccessService
{
    public function __construct(
        private McpActingCredentialService $credentials,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /** Whether this person may give a credential for this scope the admin scope. */
    public function canDelegate(?User $creator, ScopeTypeEnum $scopeType, string $scopeId): bool
    {
        return $creator !== null && $creator->is_active && $scopeType === ScopeTypeEnum::Organisation
            && $this->isUnlimitedOwner($this->credentials->perimeterOf($creator, $this->scopeColumns->forScope($scopeType, $scopeId)[0], $scopeType, $scopeId));
    }

    /**
     * Resolves the credential and its creator for one call. Nothing is cached between calls.
     *
     * @throws ContractException
     */
    public function actor(ApiKey $key, PerimeterData $keyPerimeter, ApiKeyScopeEnum $scope): McpReviewActorData
    {
        if (! $key->hasScope($scope)) {
            throw new ContractException(ContractErrorCodeEnum::AbilityMissing, 'Ability '.$scope->value.' is required.');
        }

        if ($keyPerimeter->scopeType !== ScopeTypeEnum::Organisation || $keyPerimeter->isLimited()) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Admin tools need a key for the whole organisation, without area or folder limits.');
        }

        $person = $this->credentials->creator($key);
        $personPerimeter = $person === null ? null
            : $this->credentials->perimeterOf($person, $key->organisation_id, $keyPerimeter->scopeType, $keyPerimeter->scopeId);

        if ($person === null || $personPerimeter === null || ! $this->isUnlimitedOwner($personPerimeter)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key must own the whole organisation, without area or folder limits.');
        }

        return new McpReviewActorData($key, $keyPerimeter, $person, $personPerimeter);
    }

    private function isUnlimitedOwner(?PerimeterData $perimeter): bool
    {
        return $perimeter?->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }
}
