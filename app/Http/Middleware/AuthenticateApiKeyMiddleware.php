<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Data\ApiKeyRecordData;
use App\Data\McpErrorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyIssuerService;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\Enums\KeyRejectionCodeEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\Http\KeyContextService;
use Qiick\ApiKeys\ScopeData;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves Authorization: Bearer <api_key> into perimeter + api key attributes.
 *
 * qiick/laravel-api-keys verifies the key in its fixed order (failed-attempt limit, IP allowlist,
 * secret, state, organisation, {@see ApiKeyAuthorizerService}, scopes, rate limit) and this class
 * renders its refusals in the REST and MCP contracts. Never establishes a web session. Failures use
 * RFC 6750 `error` values alongside the existing contract `code` so agents already branching on
 * `code` keep working.
 */
final class AuthenticateApiKeyMiddleware
{
    private const int RATE_LIMIT_WINDOW_SECONDS = 60;

    /** The per-key policy's identifier in the RateLimit fields; never the key itself (draft-ietf-httpapi-ratelimit-headers-12 §10). */
    private const string RATE_LIMIT_POLICY = 'api-key';

    public function __construct(
        private readonly ApiKeyAuthenticationService $authenticator,
        private readonly ApiKeyIssuerService $keys,
        private readonly ApiKeyAuthorizerService $authorizer,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $this->bearerToken($request) ?? '';

        try {
            $record = $this->authenticator->authenticate(
                $plain,
                KeyContextService::fromRequest($request, $this->organisationId($request, $plain)),
                ScopeData::tryFromString(ApiKeyScopeEnum::BrainRead->value),
            )->record;
        } catch (ApiKeyRejectionException $rejection) {
            return $this->rejected($request, $rejection);
        }

        $key = $record instanceof ApiKeyRecordData ? $record->key : null;
        $perimeter = $key === null ? null : $this->authorizer->perimeterOf($key);

        if ($key === null || $perimeter === null) {
            return $this->rejected($request, ApiKeyRejectionException::invalidToken());
        }

        // API-key auth binds the key on the request only — never a web session.
        $request->attributes->set('instituta.api_key', $key);
        $request->attributes->set('instituta.perimeter', $perimeter);

        $context = app(AccessContext::class);
        $context->push(new ActorContextData(ActorKindEnum::ApiKey, null, $key->id));

        try {
            return $next($request);
        } finally {
            $context->pop();
        }
    }

    /**
     * No route names an organisation: the stored key does. The optional header can only assert the
     * same one, and the authenticator compares it after the secret, with the generic refusal.
     */
    private function organisationId(Request $request, #[\SensitiveParameter] string $plain): ?string
    {
        return $request->header('X-Instituta-Organisation') ?? $this->keys->findByPublicPart($plain)?->organisation_id;
    }

    private function bearerToken(Request $request): ?string
    {
        $header = $request->header('Authorization');

        if (! is_string($header) || ! str_starts_with($header, 'Bearer ')) {
            return null;
        }

        // Do not trim: whitespace (including a trailing newline) must fail the
        // token pattern itself, not be silently stripped before validation.
        $token = substr($header, 7);

        return $token !== '' ? $token : null;
    }

    private function rejected(Request $request, ApiKeyRejectionException $rejection): Response
    {
        return match ($rejection->getStatusCode()) {
            Response::HTTP_UNAUTHORIZED => $this->refuse($request, $rejection->getMessage(), 401, -32001, ContractErrorCodeEnum::Unauthenticated, 'invalid_token'),
            Response::HTTP_TOO_MANY_REQUESTS => $this->tooManyRequests($request, $rejection),
            Response::HTTP_SERVICE_UNAVAILABLE => $this->refuse($request, $rejection->getMessage(), 503, -32603, ContractErrorCodeEnum::RequestFailed, null),
            default => $rejection->errorCode() === KeyRejectionCodeEnum::InsufficientScope->value
                ? $this->refuse($request, 'Scope brain:read is required.', 403, -32003, ContractErrorCodeEnum::AbilityMissing, 'insufficient_scope', ApiKeyScopeEnum::BrainRead->value)
                : $this->refuse($request, $rejection->getMessage(), 403, -32003, ContractErrorCodeEnum::Forbidden, null),
        };
    }

    /** The key's own limit names the window's reset; the failed-attempt limit of the address does not. */
    private function tooManyRequests(Request $request, ApiKeyRejectionException $rejection): Response
    {
        $headers = $rejection->getHeaders();
        $isKeyLimit = isset($headers['X-RateLimit-Reset']);
        $retryAfterSeconds = max(1, (int) $headers['Retry-After']);

        $response = $this->refuse(
            $request,
            $isKeyLimit ? 'API key rate limit exceeded.' : 'Too many authentication attempts.',
            429,
            -32029,
            ContractErrorCodeEnum::RateLimited,
            null,
            retryAfterSeconds: $retryAfterSeconds,
        );
        $response->headers->set('Retry-After', (string) $retryAfterSeconds);

        if ($isKeyLimit) {
            // Same fields as the instituta-api throttle (draft §2, §3, §5): exhausted, w equals Retry-After.
            $response->headers->set('RateLimit-Policy', '"'.self::RATE_LIMIT_POLICY.'";q='.$headers['X-RateLimit-Limit'].';w='.self::RATE_LIMIT_WINDOW_SECONDS);
            $response->headers->set('RateLimit', '"'.self::RATE_LIMIT_POLICY.'";a=0;w='.$retryAfterSeconds);
        } else {
            $response->headers->set('X-RateLimit-Limit', (string) $headers['X-RateLimit-Limit']);
            $response->headers->set('X-RateLimit-Remaining', '0');
        }

        return $response;
    }

    private function isRestApi(Request $request): bool
    {
        return $request->is('api/*');
    }

    /**
     * REST answers `{message, error}`; MCP a JSON-RPC error whose `data.error`
     * carries the contract code (#227). RFC 6750 `error` stays in WWW-Authenticate.
     */
    private function refuse(
        Request $request,
        string $message,
        int $status,
        int $jsonRpcCode,
        ContractErrorCodeEnum $code,
        ?string $rfcError,
        ?string $scope = null,
        ?int $retryAfterSeconds = null,
    ): Response {
        if ($this->isRestApi($request)) {
            // Fleet machine field is `error` (contract enum). RFC 6750 stays in WWW-Authenticate.
            $payload = ['message' => $message, 'error' => $code->value];

            if ($scope !== null) {
                $payload['scope'] = $scope;
            }

            $response = response()->json($payload, $status);

            if ($rfcError !== null) {
                $response->headers->set('WWW-Authenticate', 'Bearer error="'.$rfcError.'"');
            }

            return $response;
        }

        $errorData = new McpErrorData($code, retryAfterSeconds: $retryAfterSeconds);
        $data = ['error' => $code->value] + $errorData->toArray();

        if ($rfcError !== null) {
            $data['oauth_error'] = $rfcError;
        }

        if ($scope !== null) {
            $data['scope'] = $scope;
        }

        $response = response()->json([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => $jsonRpcCode,
                'message' => $errorData->text($message),
                'data' => $data,
            ],
        ], $status);

        if ($rfcError !== null) {
            $challenge = 'Bearer error="'.$rfcError.'"';

            if ($scope !== null) {
                $challenge .= ', scope="'.$scope.'"';
            }

            $response->headers->set('WWW-Authenticate', $challenge);
        }

        return $response;
    }
}
