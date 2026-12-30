<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\AgentLessonData;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\BrainWriteGateService;
use App\Services\CredentialLockService;
use App\Services\Mcp\McpAdminAccessService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\McpApiKeyLifetimeService;
use App\Services\NativePublishingPolicyService;
use App\Services\PerimeterScopeColumnsService;
use DateTimeImmutable;
use InvalidArgumentException;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * Issues a new API key for a principal (plain secret returned once).
 *
 * Empty scopes are refused. `brain:write` requires an owner/member key role and
 * principal, and an issuer who can themselves propose Brain changes. The plaintext
 * never enters the activity log.
 */
final class CreateApiKeyAction
{
    public function __construct(
        private readonly ApiKeyIssuerService $issuer,
        private readonly BrainGrantService $grants,
        private readonly BrainGrantGovernanceService $governance,
        private readonly PrincipalDirectoryContract $principals,
        private readonly PerimeterScopeColumnsService $scopeColumns,
        private readonly WriteBrainGrantAction $writeGrant,
        private readonly WriteResourceGrantAction $writeResourceGrant,
        private readonly McpApiKeyLifetimeService $lifetime,
        private readonly CredentialLockService $locks,
        private readonly BrainWriteGateService $writeGate = new BrainWriteGateService,
    ) {}

    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $ipAllowlist
     * @param  list<string>  $areas  Narrows the grant's areas (#334); empty: the grant's.
     * @param  list<string>  $pathPrefixes  Narrows the grant's folders (#334); empty: the grant's.
     * @return array{key: ApiKey, plain: string}
     */
    public function execute(
        Principal $principal,
        string $name,
        ScopeTypeEnum $scopeType,
        string $scopeId,
        RoleEnum $role,
        VisibilityEnum $maxVisibility,
        array $scopes = [ApiKeyScopeEnum::BrainRead->value],
        ?array $ipAllowlist = null,
        ?int $rateLimitPerMinute = null,
        ?\DateTimeInterface $expiresAt = null,
        ?User $createdBy = null,
        array $areas = [],
        array $pathPrefixes = [],
        bool $isOwnerEquivalent = false,
        CredentialKindEnum $credentialKind = CredentialKindEnum::ApiKey,
        bool $isOwnerGrantRequired = false,
        ?string $lessonActivity = null,
    ): array {
        if ($lessonActivity !== null && ($scopeType !== ScopeTypeEnum::Product || $credentialKind !== CredentialKindEnum::ApiKey
            || ! in_array($lessonActivity, AgentLessonData::ACTIVITIES, true))) {
            throw new ApiKeyScopeException('Lesson activity requires a supported activity and a product-scoped API key.');
        }

        $scopes = ApiKeyScopeEnum::normalize($scopes);

        if ($scopes === []) {
            throw new ApiKeyScopeException('API key scopes must not be empty.');
        }

        if (in_array(ApiKeyScopeEnum::BrainWrite->value, $scopes, true)) {
            if (! in_array($role, [RoleEnum::Owner, RoleEnum::Member], true)) {
                throw new ApiKeyScopeException('Guest keys cannot hold brain:write.');
            }

            if (! $this->writeGate->principalMayHoldWriteAbility($principal)) {
                throw new ApiKeyScopeException('Ability brain:write needs an owner or member grant on the key principal.');
            }

            if ($createdBy !== null) {
                // Bound to the key's organisation so a guest seat elsewhere cannot
                // refuse Write here, and a guest seat here still refuses.
                $issuer = Principal::query()
                    ->where('user_id', $createdBy->id)
                    ->where('type', Principal::HUMAN_TYPE)
                    ->where('organisation_id', $principal->organisation_id)
                    ->first();

                if ($issuer === null || ! $this->writeGate->principalMayHoldWriteAbility($issuer)) {
                    throw new ApiKeyScopeException('Only users who can propose Brain changes may issue brain:write keys.');
                }
            }
        }

        if (in_array(ApiKeyScopeEnum::SourcesWrite->value, $scopes, true) && $role !== RoleEnum::Owner) {
            throw new ApiKeyScopeException('Only owner keys can hold sources:write.');
        }

        // OAuth bridge rows follow their grant lifecycle and cannot authenticate as API keys.
        if ($credentialKind === CredentialKindEnum::ApiKey) {
            $expiresAt = $this->lifetime->expirationForIssue($expiresAt, now()->toImmutable());
        }

        $requested = new BrainGrantData($scopeId, $scopeType, $role, $maxVisibility, $areas, $pathPrefixes,
            $expiresAt === null ? null : DateTimeImmutable::createFromInterface($expiresAt));

        $connection = $principal->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $this->governance->provision(fn (): array => $connection->transaction(function () use ($connection, $principal, $name, $scopeType, $scopeId, $role, $maxVisibility, $scopes, $ipAllowlist, $rateLimitPerMinute, $expiresAt, $createdBy, $requested, $isOwnerEquivalent, $credentialKind, $isOwnerGrantRequired, $lessonActivity): array {
            AccessAuthorityLockService::acquire($connection);
            // The owner chain after the mutex, in the global order (CredentialLockService): a deactivation
            // up the chain either committed before (refused below) or waits until this key exists and revokes it.
            $locked = $this->locks->lock($this->locks->ownerChain($principal->id), []);
            $principal = ($locked['principals']->get($principal->id) ?? throw new InvalidArgumentException('API key perimeter is not covered by a grant.'))->loadMissing('user');
            $organisationId = $principal->organisation_id;

            if ($organisationId === null || $this->scopeColumns->forScope($scopeType, $scopeId)[0] !== $organisationId
                || ! $this->locks->isChainActive($principal->id, $locked['principals']) || ! $this->principals->isActive($principal->id)) {
                throw new InvalidArgumentException('API key perimeter is not covered by a grant.');
            }

            $grant = $this->credentialGrant($principal, $requested, $isOwnerGrantRequired);
            $owner = $this->humanOwner($principal);

            $delegation = app(NativePublishingPolicyService::class);
            foreach ([ApiKeyScopeEnum::BrainPublish, ApiKeyScopeEnum::BrainDelete] as $ability) {
                if (ApiKeyScopeEnum::grants($scopes, $ability) && (! ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainWrite)
                    || ! $delegation->canDelegate($createdBy ?? $principal->user, $scopeType, $scopeId, $ability))) {
                    throw new ApiKeyScopeException('The key creator cannot delegate '.$ability->value.' in this scope.');
                }
            }

            if (ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainReviewRead)
                && ! app(McpReviewAccessService::class)->canDelegate($createdBy ?? $principal->user, $scopeType, $scopeId)) {
                throw new ApiKeyScopeException('Only an owner of this scope can issue a key with a brain-review scope.');
            }

            if (ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::AdminRead)
                && ($grant->areas !== [] || $grant->pathPrefixes !== []
                    || ! app(McpAdminAccessService::class)->canDelegate($createdBy ?? $principal->user, $scopeType, $scopeId))) {
                throw new ApiKeyScopeException('Only an owner of the whole organisation can issue a key with an admin scope, without area or folder limits.');
            }

            if ($isOwnerEquivalent && ($owner === null || $principal->id !== $owner->id || $role !== RoleEnum::Owner
                || $maxVisibility !== VisibilityEnum::Restricted || $grant->areas !== [] || $grant->pathPrefixes !== [])) {
                throw new InvalidArgumentException('An owner-equivalent key needs explicit human owner provisioning.');
            }

            $secret = $this->issuer->makeSecret();
            $ceiling = $this->principals->createService('ceiling', $organisationId, 'API credential ceiling', $owner, $createdBy);

            if ($isOwnerEquivalent) {
                $this->writeResourceGrant->create(new ResourceGrantData(
                    GrantSubjectEnum::Principal, $ceiling->id, $organisationId,
                    ResourceRegistryService::OWNER_EQUIVALENT, new ResourceScopeData('boundary'), ResourceRegistryService::FOLLOW_OWNER,
                    GrantEffectEnum::Allow, expiresAt: $grant->expiresAt,
                ), isProvisioning: true);
            } else {
                $this->writeGrant->execute(GrantSubjectEnum::Principal, $ceiling->id, $organisationId, $grant, isProvisioning: true);
            }

            $key = new ApiKey([
                'name' => $name,
                'key_prefix' => $secret['key_prefix'],
                'key_hash' => $secret['hash'],
                'owner_principal_id' => $principal->id,
                'created_by' => $createdBy !== null ? $createdBy->id : $principal->user_id,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'role' => $role,
                'max_visibility' => $maxVisibility,
                'areas' => $grant->areas,
                'path_prefixes' => $grant->pathPrefixes,
                'scopes' => $scopes,
                'ip_allowlist' => $ipAllowlist,
                'rate_limit_per_minute' => $rateLimitPerMinute,
                'expires_at' => $expiresAt,
            ]);

            $key->forceFill([
                'organisation_id' => $organisationId,
                'ceiling_principal_id' => $ceiling->id,
                'ceiling_version' => 1,
                'credential_kind' => $credentialKind->value,
                'metadata' => $lessonActivity === null ? null : ['lesson_activity_type' => $lessonActivity],
            ])->save();

            activity('api-keys')
                ->performedOn($key)
                ->causedBy($createdBy ?? $principal->user)
                ->event('created')
                ->withProperties([
                    'name' => $key->name,
                    'scopes' => $key->scopes,
                    'key_prefix' => $key->key_prefix,
                    'organisation_id' => $organisationId,
                    'owner_principal_id' => $principal->id,
                    'scope_type' => $scopeType->value,
                    'scope_id' => $scopeId,
                    'role' => $role->value,
                    'areas' => $key->areas,
                    'path_prefixes' => $key->path_prefixes,
                ])
                ->log('created');

            return ['key' => $key, 'plain' => $secret['plain']];
        }));
    }

    private function credentialGrant(Principal $principal, BrainGrantData $requested, bool $isOwnerGrantRequired): BrainGrantData
    {
        $covering = $this->grants->covering($principal, $requested->scopeType, $requested->scopeId);
        if ($isOwnerGrantRequired) {
            return $this->grants->preferredOwnerGrant($covering)?->narrowForCredential($requested)
                ?? throw new InvalidArgumentException('API key areas or paths are outside the principal grant.');
        }

        foreach ($covering as $grant) {
            $credentialGrant = $grant->narrowForCredential($requested);

            if ($credentialGrant !== null) {
                return $credentialGrant;
            }
        }

        throw new InvalidArgumentException('API key areas or paths are outside the principal grant.');
    }

    private function humanOwner(Principal $principal): ?AccessPrincipal
    {
        $principalId = $principal->id;

        for ($position = 0; $position < 8; $position++) {
            $current = AccessPrincipal::query()->useWritePdo()->find($principalId);

            if ($current === null) {
                return null;
            }

            if ($current->owner_principal_id === null) {
                return $current->type === Principal::HUMAN_TYPE && $current->user_id !== null ? $current : null;
            }

            $principalId = $current->owner_principal_id;
        }

        return null;
    }
}
