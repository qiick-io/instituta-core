<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\ApiKeyScopeEnum;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Models\ApiKey;
use App\Services\ApiKeyIssuerService;
use App\Services\BrainRequestScopeService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\GrantAuthorizerContract;
use Qiick\McpOAuth\Contracts\McpCredentialBinderContract;
use Qiick\McpOAuth\Data\AuthorizationDecisionData;
use Qiick\McpOAuth\Data\GrantOperationData;
use Qiick\McpOAuth\Data\GrantRecordData;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Binds the package-verified grant to the brain request and its ordinary credential ceiling.
 */
final readonly class McpOAuthCredentialService implements ApiKeyAuthenticatorContract, GrantAuthorizerContract, McpCredentialBinderContract
{
    public const string BINDING_ATTRIBUTE = 'instituta.oauth_grant_binding';

    public function __construct(
        private ApiKeyIssuerService $issuer,
        private AuthenticateApiKeyMiddleware $apiKeys,
        private BrainRequestScopeService $perimeters,
    ) {}

    public function isApiKeyShaped(string $bearer): bool
    {
        return $this->issuer->publicPartFromToken($bearer) !== null;
    }

    public function authenticate(Request $request, string $bearer): object
    {
        $response = $this->apiKeys->handle($request, fn (): Response => response()->noContent());
        $key = $request->attributes->get('instituta.api_key');

        if (! $key instanceof ApiKey) {
            throw new HttpException($response->getStatusCode(), 'API key authentication failed.', headers: $response->headers->all());
        }

        return $key;
    }

    public function bindApiKey(Request $request, object $apiKey): void
    {
        abort_unless($apiKey instanceof ApiKey, 401);

        $request->attributes->set('instituta.api_key', $apiKey);
        $request->attributes->set('instituta.perimeter', $this->perimeters->fromApiKey($apiKey));
    }

    public function authorize(Request $request, GrantRecordData $grant, GrantOperationData $requestedOperation): AuthorizationDecisionData
    {
        $key = $this->credential($request, $grant);

        if ($key === null || ! $key->hasScope(ApiKeyScopeEnum::BrainRead)) {
            return AuthorizationDecisionData::invalidToken('The grant is no longer available.');
        }

        try {
            $this->perimeters->fromApiKey($key);
        } catch (InvalidArgumentException) {
            return AuthorizationDecisionData::invalidToken('The grant is no longer available.');
        }

        return AuthorizationDecisionData::allow();
    }

    public function bindGrant(Request $request, GrantRecordData $grant): void
    {
        $key = $this->credential($request, $grant);
        abort_unless($key instanceof ApiKey, 401);

        try {
            $perimeter = $this->perimeters->fromApiKey($key);
        } catch (InvalidArgumentException) {
            abort(401);
        }

        $request->attributes->set('instituta.api_key', $key);
        $request->attributes->set('instituta.perimeter', $perimeter);
        $request->attributes->set(self::BINDING_ATTRIBUTE, $grant->binding);

        if ($key->last_used_at === null || $key->last_used_at->lte(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->save();
        }
    }

    private function credential(Request $request, GrantRecordData $grant): ?ApiKey
    {
        $binding = $grant->binding;
        $requestedOrganisation = $request->header('X-Instituta-Organisation');

        if ($binding === null || $binding->organisationId === null
            || ($requestedOrganisation !== null && $requestedOrganisation !== $binding->organisationId)) {
            return null;
        }

        return ApiKey::query()->useWritePdo()->with('principal')
            ->whereKey($grant->id)->where('oauth_client_id', $grant->clientId)
            ->where('organisation_id', $binding->organisationId)->where('owner_principal_id', $binding->principalId)
            ->where('ceiling_principal_id', $binding->ceilingPrincipalId)->where('ceiling_version', $binding->ceilingVersion)
            ->whereNull('revoked_at')->first();
    }
}
