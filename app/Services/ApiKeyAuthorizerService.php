<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\ApiKeyRecordData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use InvalidArgumentException;
use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\ResourceRestrictionsData;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Throwable;
use WeakMap;

/**
 * Instituta's rules on top of qiick/laravel-api-keys: a key works only while its principal chain
 * and credential ceiling are active and still hold a grant on the key's scope, and on MCP only
 * within the maximum key lifetime. Bound per request, so the perimeter it resolves is reused once.
 */
final class ApiKeyAuthorizerService implements KeyAuthorizerContract, ScopeVocabularyContract
{
    private const string MCP_ROUTE = 'mcp.server';

    /** @var WeakMap<ApiKey, PerimeterData> */
    private WeakMap $perimetersByKey;

    public function __construct(
        private readonly BrainRequestScopeService $perimeters,
        private readonly McpApiKeyLifetimeService $mcpLifetime,
    ) {
        $this->perimetersByKey = new WeakMap;
    }

    /** The live perimeter resolved while the key was authenticated, or null when it was refused. */
    public function perimeterOf(ApiKey $key): ?PerimeterData
    {
        return $this->perimetersByKey[$key] ?? null;
    }

    /** A lost grant or owner answers 401, as an expired key does, so a client asks for a new credential. */
    public function authorizeActor(ApiKeyRecordContract $record, KeyContextData $context): AuthorizationDecisionData
    {
        if (! $record instanceof ApiKeyRecordData) {
            return AuthorizationDecisionData::deny('Unknown API key record.');
        }

        $refusal = $context->routeName === self::MCP_ROUTE ? $this->mcpLifetimeRefusal($record->key) : null;
        $refusal ??= $this->principalRefusal($record->key);

        if ($refusal !== null) {
            return AuthorizationDecisionData::deny($refusal);
        }

        try {
            // Checks every owner up the principal chain (PrincipalDirectoryContract::isActive) once.
            $this->perimetersByKey[$record->key] = $this->perimeters->fromApiKey($record->key);
        } catch (InvalidArgumentException $exception) {
            return AuthorizationDecisionData::deny($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return AuthorizationDecisionData::deny('API key cannot be resolved.');
        }

        return AuthorizationDecisionData::allow();
    }

    /** The authenticator already checked the required scope; each write route and tool checks its own. */
    public function authorizeScopes(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::allow();
    }

    public function authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return $record instanceof ApiKeyRecordData && $this->perimeterOf($record->key) !== null
            ? AuthorizationDecisionData::allow()
            : AuthorizationDecisionData::deny('API key has no usable perimeter.');
    }

    /**
     * Scopes only name abilities: the owner's current role and grants bound them where they are
     * used (perimeter, BrainWriteGateService and the delegation policies).
     *
     * @param  list<string>  $knownScopes
     * @return list<string>
     */
    public function scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContextData $context): array
    {
        return $knownScopes;
    }

    /**
     * Empty: the row's own limit, or `api.default_rate_limit_per_minute`.
     *
     * @return list<never>
     */
    public function rateLimit(ApiKeyRecordContract $record, KeyContextData $context): array
    {
        return [];
    }

    /** Instituta issues no resource restrictions, so a key that carries some is refused. */
    public function authorizeResources(ApiKeyRecordContract $record, ResourceRestrictionsData $resources, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::deny('API keys carry no resource restrictions.');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return ApiKeyScopeEnum::values();
    }

    public function contains(string $value): bool
    {
        return ApiKeyScopeEnum::tryFrom($value) !== null;
    }

    private function mcpLifetimeRefusal(ApiKey $key): ?string
    {
        if ($key->expires_at === null) {
            return 'MCP API keys require an expiry.';
        }

        // A long-lived key must stay ineligible even when its expiry is approaching.
        if ($key->created_at === null || $key->expires_at->gt($this->mcpLifetime->deadline($key->created_at))) {
            return 'MCP API key exceeds the maximum lifetime of '.$this->mcpLifetime->maximumDays().' days.';
        }

        return null;
    }

    private function principalRefusal(ApiKey $key): ?string
    {
        $key->loadMissing('principal');
        $principal = $key->principal;

        if ($principal === null || $principal->deactivated_at !== null) {
            return 'API key principal is inactive.';
        }

        return $principal->expires_at?->isPast() === true ? 'API key principal has expired.' : null;
    }
}
