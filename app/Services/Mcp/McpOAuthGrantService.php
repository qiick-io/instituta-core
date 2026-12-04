<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\GrantRecordData;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakMap;

/**
 * Uses the same credential, ceiling and session identifiers for OAuth and CI keys.
 * The OAuth credential has no usable API secret and Passport binds its grant before issuing tokens.
 */
final class McpOAuthGrantService implements GrantCeilingContract, GrantStoreContract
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
        $role = ApiKeyScopeEnum::grants($decision->scopes, ApiKeyScopeEnum::BrainWrite) ? RoleEnum::Member : RoleEnum::Guest;
        $clientName = Passport::client()->newQuery()->whereKey($decision->clientId)->value('name');
        $issued = $this->createKey->execute(
            $principal,
            is_string($clientName) ? 'MCP OAuth: '.Str::limit($clientName, 240) : 'MCP OAuth client',
            $perimeter->scopeType,
            $perimeter->scopeId,
            $role,
            $perimeter->maxVisibility === VisibilityEnum::Restricted ? VisibilityEnum::Internal : $perimeter->maxVisibility,
            scopes: $decision->scopes,
            createdBy: $user,
            areas: $perimeter->areas,
            pathPrefixes: $perimeter->pathPrefixes,
        );
        $credential = $issued['key'];
        $credential->forceFill([
            'credential_kind' => CredentialKindEnum::OauthGrant->value,
            'oauth_client_id' => $decision->clientId,
            'oauth_resource_scopes' => $decision->resourceScopes,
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
            ->whereKeyNot($credential->id), RevocationReasonEnum::Reconsent);

        return $this->record($credential);
    }

    public function revoke(string $grantId, ?string $actorIdentifier, RevocationReasonEnum $reason): void
    {
        $this->revokeMatching($this->credentials()->whereKey($grantId), $reason);
    }

    public function revokeAllForClient(string $clientId, ?string $actorIdentifier, RevocationReasonEnum $reason): void
    {
        $this->revokeMatching($this->credentials()->where('oauth_client_id', $clientId), $reason);
    }

    public function purgeRevokedBefore(DateTimeImmutable $cutoff): int
    {
        $deleted = 0;
        $this->credentials()->where('revoked_at', '<', $cutoff)->chunkById(100, function ($credentials) use (&$deleted): void {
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
        return array_values($this->credentials()->where('created_by', $user->getAuthIdentifier())->whereNull('revoked_at')
            ->get()->map(fn (ApiKey $credential): GrantRecordData => $this->record($credential))->values()->all());
    }

    public function bindingKey(GrantRecordData $grant): string
    {
        return $grant->id;
    }

    /** @return Builder<ApiKey> */
    private function credentials(): Builder
    {
        return ApiKey::query()->useWritePdo()->whereNotNull('oauth_client_id');
    }

    /** @param Builder<ApiKey> $credentials */
    private function revokeMatching(Builder $credentials, RevocationReasonEnum $reason): void
    {
        $credentials->whereNull('revoked_at')->update(['revoked_at' => now(), 'oauth_revocation_reason' => $reason->value]);
    }

    private function record(ApiKey $credential): GrantRecordData
    {
        return new GrantRecordData(
            id: $credential->id,
            clientId: $credential->oauth_client_id ?? throw new AccessDeniedHttpException('The credential is unavailable.'),
            userIdentifier: (string) $credential->created_by,
            revoked: $credential->revoked_at !== null,
            scopes: $credential->scopes,
            authorizedAt: $credential->created_at?->toDateTimeImmutable(),
            lastUsedAt: $credential->last_used_at?->toDateTimeImmutable(),
            display: ['scope' => $credential->scope_type->value, 'scope_id' => $credential->scope_id],
            revokedAt: $credential->revoked_at?->toDateTimeImmutable(),
            revocationReason: RevocationReasonEnum::tryFrom($credential->oauth_revocation_reason ?? ''),
            resourceScopes: $credential->oauth_resource_scopes ?? [],
        );
    }
}
