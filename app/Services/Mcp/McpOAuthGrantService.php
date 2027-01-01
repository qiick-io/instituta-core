<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Actions\CreateApiKeyAction;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\CredentialLockService;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\AdminGrantOversightContract;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\RevokedGrantHistoryContract;
use Qiick\McpOAuth\Data\AdminGrantFiltersData;
use Qiick\McpOAuth\Data\AdminGrantOverviewData;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\GrantRecordData;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakMap;

/**
 * Uses the same credential, ceiling and session identifiers for OAuth and CI keys.
 * The OAuth credential has no usable API secret and Passport binds its grant before issuing tokens.
 */
final class McpOAuthGrantService implements AccountGrantStoreContract, AdminGrantOversightContract, GrantCeilingContract, RevokedGrantHistoryContract
{
    /** @var WeakMap<ConsentDecisionData, ApiKey> */
    private WeakMap $pendingCredentials;

    public function __construct(
        private readonly CreateApiKeyAction $createKey,
        private readonly BrainGrantService $grants,
        private readonly McpOAuthConsentService $consent,
    ) {
        $this->pendingCredentials = new WeakMap;
    }

    public function issue(ConsentDecisionData $decision, string $principalId): string
    {
        $principal = Principal::query()->useWritePdo()->find($principalId);
        $user = $principal?->user;
        $perimeter = $user instanceof User ? $this->consent->currentPerimeter(request(), $user) : null;

        if ($perimeter === null || $perimeter->principalId !== $principalId
            || $decision->organisationId !== $principal->organisation_id) {
            throw new AccessDeniedHttpException('Your current brain scope cannot authorize this connection.');
        }

        $this->consent->validate(request(), $user, $decision);
        $grant = $this->consent->credentialGrant($perimeter, $decision->scopes);
        $clientName = Passport::client()->newQuery()->whereKey($decision->clientId)->value('name');
        $issued = $this->createKey->execute(
            $principal,
            is_string($clientName) ? 'MCP OAuth: '.Str::limit($clientName, 240) : 'MCP OAuth client',
            $grant->scopeType,
            $grant->scopeId,
            $grant->role,
            $grant->visibility,
            scopes: $decision->scopes,
            createdBy: $user,
            areas: $grant->areas,
            pathPrefixes: $grant->pathPrefixes,
            credentialKind: CredentialKindEnum::OauthGrant,
        );
        $credential = $issued['key'];
        $credential->forceFill([
            'oauth_client_id' => $decision->clientId,
            'oauth_resource_scopes' => $decision->resourceScopes,
            'metadata' => [...($credential->metadata ?? []), 'oauth_sensitive_scopes' => $decision->sensitiveScopes],
        ])->save();
        $this->pendingCredentials[$decision] = $credential;

        return $credential->ceiling_principal_id ?? throw new AccessDeniedHttpException('The connection has no credential ceiling.');
    }

    public function isCeilingForDecision(ConsentDecisionData $decision, string $ceilingPrincipalId): bool
    {
        $credential = $this->pendingCredentials[$decision] ?? null;
        $ceiling = Principal::query()->useWritePdo()->where('type', 'ceiling')->find($ceilingPrincipalId);

        if ($credential === null || $ceiling === null || $credential->ceiling_principal_id !== $ceilingPrincipalId
            || $this->grants->isOwnerEquivalent($ceiling)) {
            return false;
        }

        $grant = $this->grants->directScopeGrant($ceiling, $credential->scope_type, $credential->scope_id);

        return $grant !== null
            && $decision->resources === [$grant->scopeType->value.':'.$grant->scopeId]
            && $grant->role === $credential->role
            && $grant->visibility === $credential->max_visibility
            && $grant->areas === $credential->areas
            && $grant->pathPrefixes === $credential->path_prefixes;
    }

    public function organisationForDenial(Request $request, Authenticatable $user): ?string
    {
        return $this->consent->organisation($this->consent->currentPerimeter($request, $user));
    }

    public function find(string $grantId): ?GrantRecordData
    {
        $credential = $this->credentials()->find($grantId);

        return $credential === null || $credential->created_by === null ? null : $this->record($credential);
    }

    public function replace(ConsentDecisionData $decision): GrantRecordData
    {
        $credential = $this->pendingCredentials[$decision] ?? throw new AccessDeniedHttpException('No credential was issued for this decision.');
        unset($this->pendingCredentials[$decision]);

        $this->revokeMatching($this->credentials()->where('oauth_client_id', $decision->clientId)
            ->where('organisation_id', $decision->organisationId)->where('created_by', $decision->userIdentifier)
            ->whereKeyNot($credential->id), RevocationReasonEnum::Reconsent, $credential);

        return $this->record($credential);
    }

    public function revoke(string $grantId, ?string $actorIdentifier, RevocationReasonEnum $reason): bool
    {
        return $this->revokeMatching($this->credentials()->whereKey($grantId), $reason, actorIdentifier: $actorIdentifier) === 1;
    }

    public function revokeAllForClient(string $clientId, ?string $actorIdentifier, RevocationReasonEnum $reason): void
    {
        $this->revokeMatching($this->credentials()->where('oauth_client_id', $clientId), $reason, actorIdentifier: $actorIdentifier);
    }

    public function purgeRevokedBefore(DateTimeImmutable $cutoff): int
    {
        $deleted = 0;
        // A replaced grant stays while it links an open proposal to the grant that took over.
        $this->credentials()->where('revoked_at', '<', $cutoff)->where(static fn (Builder $grants) => $grants->whereNull('replaced_by_api_key_id')
            ->orWhereNotIn('id', Proposal::query()->open()->whereNotNull('api_key_id')->select('api_key_id')))->chunkById(100, function ($credentials) use (&$deleted): void {
                $deleted += $this->credentials()->whereKey($credentials->modelKeys())->delete();
            });

        return $deleted;
    }

    public function everAuthorized(array $clientIds): array
    {
        /** @var list<string> $authorised */
        $authorised = $this->credentials()->whereIn('oauth_client_id', $clientIds)->distinct()->pluck('oauth_client_id')->all();

        return $authorised;
    }

    public function activeForUser(Authenticatable $user): array
    {
        return $this->activeAcrossOrganisationsForUser($user);
    }

    public function activeAcrossOrganisationsForUser(Authenticatable $user): array
    {
        return array_values($this->activeForAccount($user)->get()->map($this->record(...))->all());
    }

    public function hasActiveForUser(User $user): bool
    {
        return $this->activeForAccount($user)->exists();
    }

    /** @return Builder<ApiKey> */
    private function activeForAccount(Authenticatable $user): Builder
    {
        return $this->credentials()->where('created_by', $user->getAuthIdentifier())->whereNull('revoked_at');
    }

    public function revokedForUserSince(Authenticatable $user, DateTimeImmutable $cutoff): array
    {
        return array_values($this->credentials()->where('created_by', $user->getAuthIdentifier())
            ->where('revoked_at', '>', $cutoff)->latest('revoked_at')
            ->get()->map($this->record(...))->all());
    }

    public function bindingKey(GrantRecordData $grant): string
    {
        return $grant->id;
    }

    public function canManageOrganisation(Authenticatable $actor, string $organisationId): bool
    {
        $user = $actor instanceof User ? User::query()->useWritePdo()->find($actor->id) : null;
        if ($user === null || ! $user->is_active) {
            return false;
        }

        app(EffectivePermissionResolverService::class)->forget($user);
        $organisation = Organisation::query()->useWritePdo()->find($organisationId);

        return $organisation !== null && $user->can('manageMcpGrants', $organisation);
    }

    /** @return list<array{id: string, name: string}> */
    public function organisationsForOversight(User $user): array
    {
        $organisations = Organisation::query()->useWritePdo()->orderBy('name');

        if (! app(EffectivePermissionResolverService::class)->isSuperAdmin($user)) {
            $organisations->whereHas('principals', fn (Builder $principals) => $principals
                ->where('user_id', $user->id)->where('type', Principal::HUMAN_TYPE)->active());
        }

        $choices = [];
        foreach ($organisations->get(['id', 'name']) as $organisation) {
            if ($user->is_active && $user->can('manageMcpGrants', $organisation)) {
                $choices[] = ['id' => $organisation->id, 'name' => $organisation->name];
            }
        }

        return $choices;
    }

    public function isProtectedUser(string $userIdentifier): bool
    {
        $user = User::query()->useWritePdo()->find($userIdentifier);

        return $user === null || app(EffectivePermissionResolverService::class)->holdsSuperAdminRole($user);
    }

    public function findInOrganisation(string $organisationId, string $grantId): ?GrantRecordData
    {
        $credential = $this->credentials()->where('organisation_id', $organisationId)->whereNotNull('created_by')->find($grantId);

        return $credential === null ? null : $this->record($credential);
    }

    public function forOrganisation(string $organisationId, AdminGrantFiltersData $filters): AdminGrantOverviewData
    {
        $query = $this->credentials()->where('organisation_id', $organisationId)->whereHas('creator');
        if ($filters->user !== null) {
            $query->whereHas('creator', fn (Builder $users) => $users->where('public_id', $filters->user));
        }
        if ($filters->client !== null) {
            $query->where('oauth_client_id', $filters->client);
        }

        $active = (clone $query)->whereNull('revoked_at')->count();
        $revoked = (clone $query)->whereNotNull('revoked_at')->count();
        match ($filters->status) {
            'active' => $query->whereNull('revoked_at'),
            'revoked' => $query->whereNotNull('revoked_at'),
            default => null,
        };
        $page = $query->with('creator')->latest('created_at')->orderByDesc('id')
            ->forPage($filters->page, AdminGrantFiltersData::pageSize())->get();
        $grantIds = array_values($page->map(static fn (ApiKey $credential): string => $credential->id)->all());
        $pending = app(ConnectedAppsService::class)->pendingRevocationsOf($grantIds);
        $permissions = app(EffectivePermissionResolverService::class);
        $grants = [];
        foreach ($page as $credential) {
            /** @var User $creator */
            $creator = $credential->creator;
            $status = $credential->revoked_at === null ? 'active' : 'revoked';

            $grants[] = [
                'id' => $credential->id,
                'userId' => $creator->public_id,
                'clientId' => (string) $credential->oauth_client_id,
                'status' => $status,
                'scopes' => $credential->scopes,
                'authorizedAt' => $credential->created_at?->toAtomString(),
                'revokedAt' => $credential->revoked_at?->toAtomString(),
                'revocationReason' => $credential->oauth_revocation_reason,
                'userName' => $creator->name,
                'clientName' => $credential->name,
                'isPending' => in_array($credential->id, $pending, true),
                'canRevoke' => $credential->revoked_at === null && ! $permissions->holdsSuperAdminRole($creator),
            ];
        }

        return new AdminGrantOverviewData($grants, match ($filters->status) {
            'active' => $active,
            'revoked' => $revoked,
            default => $active + $revoked,
        }, $active, $revoked);
    }

    /** @return Builder<ApiKey> */
    private function credentials(): Builder
    {
        return ApiKey::query()->useWritePdo()->whereNotNull('oauth_client_id');
    }

    /**
     * Locks the matching credential rows in the global order (CredentialLockService) and revokes
     * those still active as last committed, so it never waits in a cycle with a deactivation.
     * Without a successor, matching grants that were replaced earlier lose the one that took over.
     *
     * @param  Builder<ApiKey>  $credentials
     * @param  ApiKey|null  $successor  The grant that takes over the open proposals of the ones it replaces.
     * @return int how many credentials this call moved from active to revoked
     */
    private function revokeMatching(Builder $credentials, RevocationReasonEnum $reason, ?ApiKey $successor = null, ?string $actorIdentifier = null): int
    {
        return DB::transaction(function () use ($credentials, $reason, $successor, $actorIdentifier): int {
            /** @var list<string> $ids */
            $ids = array_values($credentials->pluck('id')->all());
            $active = app(CredentialLockService::class)->lock([], $ids)['keys']->whereNull('revoked_at')->modelKeys();

            if ($successor === null) {
                // A replaced grant that is now revoked for its own sake hands nothing over. The new reason also keeps the upgrade from linking it again.
                $this->credentials()->whereKey($ids)->where('oauth_revocation_reason', RevocationReasonEnum::Reconsent->value)
                    ->update(['replaced_by_api_key_id' => null, 'oauth_revocation_reason' => $reason->value]);
            } else {
                // Keep one step from any earlier grant to the live one. These rows are among the locked ones.
                $this->credentials()->whereKey($ids)->whereIn('replaced_by_api_key_id', $active)->update(['replaced_by_api_key_id' => $successor->id]);
            }

            return $this->credentials()->whereKey($active)->whereNull('revoked_at')->update([
                'revoked_at' => now(), 'oauth_revocation_reason' => $reason->value, 'revoked_by' => $actorIdentifier,
                ...($successor === null ? [] : ['replaced_by_api_key_id' => $successor->id]),
                // Disabling a factor is owner-initiated, including when a worker finishes the revocation.
                ...($reason === RevocationReasonEnum::TwoFactorDisabled ? ['revoked_by' => DB::raw('created_by')] : []),
            ]);
        });
    }

    private function record(ApiKey $credential): GrantRecordData
    {
        return new GrantRecordData(
            id: $credential->id,
            clientId: $credential->oauth_client_id ?? throw new AccessDeniedHttpException('The credential is unavailable.'),
            userIdentifier: (string) $credential->created_by,
            isRevoked: $credential->revoked_at !== null,
            scopes: $credential->scopes,
            authorizedAt: $credential->created_at?->toDateTimeImmutable(),
            lastUsedAt: $credential->last_used_at?->toDateTimeImmutable(),
            display: ['scope' => $credential->scope_type->value, 'scope_id' => $credential->scope_id],
            revokedAt: $credential->revoked_at?->toDateTimeImmutable(),
            revocationReason: RevocationReasonEnum::tryFrom($credential->oauth_revocation_reason ?? ''),
            resourceScopes: $credential->oauth_resource_scopes ?? [],
            sensitiveScopes: $credential->metadata['oauth_sensitive_scopes'] ?? [],
        );
    }
}
