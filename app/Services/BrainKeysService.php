<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Data\SessionBootstrapData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Mcp\McpAdminAccessService;
use App\Services\Mcp\McpReviewAccessService;
use Illuminate\Database\Eloquent\Builder;

/**
 * API keys list for owners: the keys of their person principal and of the agent / service
 * principals they own (#201).
 */
final class BrainKeysService
{
    public function __construct(
        private readonly ApiKeyEffectiveAccessService $effectiveAccess,
        private readonly SessionPerimeterService $sessions,
        private readonly BrainGrantService $grants,
    ) {}

    /**
     * @return array{is_owner: bool, keys: list<array<string, mixed>>}
     */
    public function listFor(User $user): array
    {
        $query = $this->ownerKeys($user);
        if ($query === null) {
            return ['is_owner' => false, 'keys' => []];
        }

        $keys = $query->with('principal')->orderByDesc('created_at')->get();

        $rows = [];

        foreach ($keys as $key) {
            $rows[] = [
                'id' => $key->id,
                'name' => $key->name,
                'principal_name' => $key->principal?->name,
                'principal_type' => $key->principal?->type->value,
                // Derived for the existing screen until registry items replace can_write.
                'can_write' => $key->hasScope(ApiKeyScopeEnum::BrainWrite),
                'display_prefix' => $key->key_prefix,
                'key_prefix' => $key->key_prefix,
                'scopes' => $key->scopes,
                'effective_access' => $this->effectiveAccess->forKey($key),
                'scope_type' => $key->scope_type->value,
                'scope_id' => $key->scope_id,
                'scope_name' => $this->sessions->labelForScope($key->scope_type, $key->scope_id) ?? __('Unknown scope'),
                'role' => $key->role->value,
                'max_visibility' => $key->max_visibility->value,
                'areas' => $key->areas,
                'path_prefixes' => $key->path_prefixes,
                'rate_limit_per_minute' => $key->rate_limit_per_minute,
                'last_used_at' => $key->last_used_at?->toIso8601String(),
                'last_used_ip' => $key->last_used_ip,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'revoked_at' => $key->revoked_at?->toIso8601String(),
                'revoked' => $key->revoked_at !== null,
            ];
        }

        return ['is_owner' => true, 'keys' => $rows];
    }

    /** @return Builder<ApiKey>|null Null for a person without a current owner grant. */
    public function ownerKeys(User $user): ?Builder
    {
        $principal = $this->sessions->personPrincipal($user);

        if (! $principal instanceof Principal) {
            return null;
        }

        $ownerGrants = $this->grants->availableFor($principal)
            ->filter(static fn (BrainGrantData $grant): bool => $grant->role === RoleEnum::Owner);

        if ($ownerGrants->isEmpty()) {
            return null;
        }

        return ApiKey::query()->whereNull('oauth_client_id')
            ->useWritePdo()
            ->where(fn (Builder $keys) => $keys->where('owner_principal_id', $principal->id)
                ->orWhereIn('owner_principal_id', $principal->ownedPrincipals()->select('id')))
            ->where(function (Builder $keys) use ($ownerGrants, $principal): void {
                foreach ($ownerGrants as $grant) {
                    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
                    $eligible = app(BrainPerimeterQueryService::class)->restrict(ApiKey::query(), $perimeter, BrainResourceRegistryService::MANAGE)->select('api_keys.id');
                    $keys->orWhereIn('api_keys.id', $eligible);
                }
            });
    }

    /**
     * The owner-grant ceiling also applies when a weaker direct grant supplies a switcher label.
     *
     * @return list<array{scope_type: string, scope_id: string, label: string, kind: string|null, logo_url: string|null}>
     */
    public function creationScopes(SessionBootstrapData $session): array
    {
        if ($session->principal === null) {
            return [];
        }

        $ownerGrants = $this->grants->availableFor($session->principal)
            ->filter(static fn (BrainGrantData $grant): bool => $grant->role === RoleEnum::Owner);
        $ownsOrganisation = $ownerGrants->contains(
            static fn (BrainGrantData $grant): bool => $grant->scopeType === ScopeTypeEnum::Organisation,
        );
        $directScopes = $ownerGrants->keyBy(static fn (BrainGrantData $grant): string => $grant->scopeType->value.':'.$grant->scopeId);
        $options = [];

        foreach ($session->scopes as $scope) {
            if ($ownsOrganisation || $directScopes->has($scope['scope_type'].':'.$scope['scope_id'])) {
                $options[] = [
                    'scope_type' => $scope['scope_type'],
                    'scope_id' => $scope['scope_id'],
                    'label' => $scope['label'],
                    'kind' => $scope['kind'] ?? null,
                    'logo_url' => $scope['logo_url'] ?? null,
                ];
            }
        }

        return $options;
    }

    /** @return array{areaOptions: list<string>, areaNames: object, canIssueWriteKey: bool, canIssuePublishKey: bool, canIssueDeleteKey: bool, canIssueReviewKey: bool, canIssueAdminKey: bool} */
    public function creationOptions(User $user, PerimeterData $perimeter): array
    {
        $publishing = app(NativePublishingPolicyService::class);
        $areas = $this->areaOptionsFor($perimeter);

        return [
            'areaOptions' => $areas,
            'areaNames' => (object) app(BrainAreaService::class)->names($perimeter, $areas),
            'canIssueWriteKey' => app(BrainWriteGateService::class)->perimeterMayPropose($perimeter),
            'canIssuePublishKey' => $publishing->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId, ApiKeyScopeEnum::BrainPublish),
            'canIssueDeleteKey' => $publishing->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId, ApiKeyScopeEnum::BrainDelete),
            'canIssueReviewKey' => app(McpReviewAccessService::class)->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId),
            'canIssueAdminKey' => app(McpAdminAccessService::class)->canDelegate($user, $perimeter->scopeType, $perimeter->scopeId),
        ];
    }

    /**
     * The areas an owner can give a key in their current scope (#334): their own when they are
     * limited, otherwise every area of the organisation.
     *
     * @return list<string>
     */
    public function areaOptionsFor(PerimeterData $perimeter): array
    {
        if ($perimeter->areas !== []) {
            return $perimeter->areas;
        }

        $used = Item::query()->withinPerimeter($perimeter)->distinct()->orderBy('area')->get(['area'])
            ->map(static fn (Item $item): string => $item->area)->all();
        $created = app(BrainAreaService::class)->canSeeAll($perimeter) ? app(BrainMapService::class)->createdAreas($perimeter->scopeId) : [];

        return array_values(array_unique([...$used, ...$created]));
    }
}
