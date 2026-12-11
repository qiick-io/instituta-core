<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Services\Authorization\BrainGrantService;
use InvalidArgumentException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/** Resolves the selected scope and its display metadata for an authenticated brain request. */
final readonly class BrainRequestScopeService
{
    public function __construct(
        private BrainGrantService $grants,
        private PerimeterScopeColumnsService $scopeColumns,
        private PrincipalDirectoryContract $principals,
    ) {}

    /** @throws InvalidArgumentException when the verified credential has no usable binding. */
    public function fromApiKey(ApiKey $key): PerimeterData
    {
        $principal = $key->principal;

        if ($principal === null || $key->organisation_id === null || $principal->organisation_id !== $key->organisation_id
            || $key->ceiling_principal_id === null || $key->revoked_at !== null || $key->expires_at?->isPast()) {
            throw new InvalidArgumentException('API key has no usable perimeter binding.');
        }

        $ceiling = Principal::query()->useWritePdo()->active()->where('organisation_id', $key->organisation_id)
            ->where('type', 'ceiling')->find($key->ceiling_principal_id);

        if (! $this->principals->isActive($principal->id) || $ceiling === null) {
            throw new InvalidArgumentException('API key principal or ceiling is inactive.');
        }

        $coverage = $this->grantForScope($principal, $key->scope_type, $key->scope_id);
        $grant = $this->grants->directScopeGrant($ceiling, $key->scope_type, $key->scope_id);

        if ($coverage === null || ($grant === null && ! $this->grants->isOwnerEquivalent($ceiling))) {
            throw new InvalidArgumentException('API key scope has no active grant.');
        }

        return $this->fromGrant($principal, $grant ?? $coverage, $key->id);
    }

    public function forScope(Principal $principal, ScopeTypeEnum $scopeType, string $scopeId): ?PerimeterData
    {
        $grant = $this->grantForScope($principal, $scopeType, $scopeId);

        return $grant === null ? null : $this->fromGrant($principal, $grant);
    }

    public function fromGrant(Principal $principal, BrainGrantData $grant, ?string $credentialId = null): PerimeterData
    {
        return new PerimeterData(
            principalId: $principal->id,
            principalType: $principal->type,
            scopeType: $grant->scopeType,
            scopeId: $grant->scopeId,
            role: $grant->role,
            maxVisibility: $grant->visibility,
            pathPrefixes: $grant->pathPrefixes,
            areas: $grant->areas,
            credentialId: $credentialId,
        );
    }

    private function grantForScope(Principal $principal, ScopeTypeEnum $scopeType, string $scopeId): ?BrainGrantData
    {
        if ($principal->organisation_id === null || $this->scopeColumns->forScope($scopeType, $scopeId)[0] !== $principal->organisation_id) {
            return null;
        }

        $grant = $this->grants->covering($principal, $scopeType, $scopeId)
            ->sortBy(static fn (BrainGrantData $grant): int => match ($grant->role) {
                RoleEnum::Owner => 0,
                RoleEnum::Member => 1,
                RoleEnum::Guest => 2,
            })->first();

        return $grant === null ? null : new BrainGrantData($scopeId, $scopeType, $grant->role, $grant->visibility, $grant->areas, $grant->pathPrefixes);
    }
}
