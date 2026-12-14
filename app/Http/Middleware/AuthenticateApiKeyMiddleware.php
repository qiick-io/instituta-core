<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Models\ApiKey;
use App\Services\ApiKeyIssuerService;
use App\Services\BrainRequestScopeService;
use App\Services\McpApiKeyLifetimeService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resolves Authorization: Bearer <api_key> into perimeter + api key attributes.
 *
 * Never establishes a web session. Failures use RFC 6750 `error` values alongside
 * the existing contract `code` so agents already branching on `code` keep working.
 * Failed guesses (missing, unknown or invalid keys) are counted per IP through
 * {@see FailedAttemptLimiterService} so auth-before-throttle still rate-limits attackers.
 */
final class AuthenticateApiKeyMiddleware
{
    private const int RATE_LIMIT_WINDOW_SECONDS = 60;

    /** The per-key policy's identifier in the RateLimit fields; never the key itself (draft-ietf-httpapi-ratelimit-headers-12 §10). */
    private const string RATE_LIMIT_POLICY = 'api-key';

    public function __construct(
        private readonly ApiKeyIssuerService $keys,
        private readonly BrainRequestScopeService $perimeters,
        private readonly McpApiKeyLifetimeService $mcpLifetime,
        private readonly FailedAttemptLimiterService $failedAttempts,
        private readonly ApiKeyUsageService $usageRecorder,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $clientIp = $request->ip();

        if ($this->failedAttempts->isBlocked($clientIp)) {
            return $this->failedAttemptsExceeded($request, $clientIp);
        }

        $plain = $this->bearerToken($request);

        if ($plain === null) {
            return $this->invalidToken($request, 'Missing Bearer API key.');
        }

        $key = $this->keys->findByPublicPart($plain);

        if ($key === null) {
            return $this->invalidToken($request, 'Invalid API key.');
        }

        // The IP allowlist before any answer about the secret or the key's state (whether it is the
        // current secret, a previous one in or after its grace or one since replaced or cleared,
        // organisation, revocation, expiry, principals, scope): from outside the allowlist every
        // token with this key's prefix gets this 403 and counts as a failed attempt.
        $clientIp = (string) $request->ip();

        if (! $key->allowsIp($clientIp)) {
            return $this->ipNotAllowed($request);
        }

        if (! $key->matchesToken($plain)) {
            return $this->invalidToken($request, 'Invalid API key.');
        }

        $requestedOrganisation = $request->header('X-Instituta-Organisation');

        if ($requestedOrganisation !== null && $requestedOrganisation !== $key->organisation_id) {
            return $this->invalidToken($request, 'API key is not assigned to this organisation.');
        }

        if ($key->revoked_at !== null) {
            return $this->invalidToken($request, 'API key has been revoked.');
        }

        if ($request->is('mcp')) {
            if ($key->expires_at === null) {
                return $this->invalidToken($request, 'MCP API keys require an expiry.');
            }

            // A long-lived key must stay ineligible even when its expiry is approaching.
            if ($key->created_at === null || $key->expires_at->gt($this->mcpLifetime->deadline($key->created_at))) {
                return $this->invalidToken($request, 'MCP API key exceeds the maximum lifetime of '.$this->mcpLifetime->maximumDays().' days.');
            }
        }

        if ($key->expires_at !== null && $key->expires_at->isPast()) {
            return $this->invalidToken($request, 'API key has expired.');
        }

        $key->loadMissing('principal');
        $principal = $key->principal;

        if ($principal === null || $principal->deactivated_at !== null) {
            return $this->invalidToken($request, 'API key principal is inactive.');
        }

        if ($principal->expires_at !== null && $principal->expires_at->isPast()) {
            return $this->invalidToken($request, 'API key principal has expired.');
        }

        if (! $key->hasScope(ApiKeyScopeEnum::BrainRead)) {
            return $this->insufficientScope($request, 'Scope brain:read is required.', ApiKeyScopeEnum::BrainRead->value);
        }

        $rateLimit = $key->rate_limit_per_minute
            ?? (int) config('api.default_rate_limit_per_minute', 60);

        if ($rateLimit > 0) {
            $rateKey = 'api-key:'.$key->getKey();

            if (RateLimiter::tooManyAttempts($rateKey, $rateLimit)) {
                $retryAfterSeconds = max(1, RateLimiter::availableIn($rateKey));
                $response = $this->refuse(
                    $request,
                    'API key rate limit exceeded.',
                    429,
                    -32029,
                    ContractErrorCodeEnum::RateLimited,
                    null,
                );
                // Same fields as the instituta-api throttle (draft §2, §3, §5): exhausted, w equals Retry-After.
                $response->headers->set('Retry-After', (string) $retryAfterSeconds);
                $response->headers->set('RateLimit-Policy', '"'.self::RATE_LIMIT_POLICY.'";q='.$rateLimit.';w='.self::RATE_LIMIT_WINDOW_SECONDS);
                $response->headers->set('RateLimit', '"'.self::RATE_LIMIT_POLICY.'";a=0;w='.$retryAfterSeconds);

                return $response;
            }

            RateLimiter::hit($rateKey, self::RATE_LIMIT_WINDOW_SECONDS);
        }

        try {
            // Checks every owner up the principal chain (PrincipalDirectoryContract::isActive) once.
            $perimeter = $this->perimeters->fromApiKey($key);
        } catch (InvalidArgumentException $exception) {
            return $this->invalidToken($request, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->invalidToken($request, 'API key cannot be resolved.');
        }

        $this->touchLastUsed($key, $clientIp);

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

    /** The first request and a changed IP must be visible even inside the write throttle. */
    private function touchLastUsed(ApiKey $key, string $clientIp): void
    {
        $now = CarbonImmutable::now();

        if (! $this->usageRecorder->shouldRecord(
            $now,
            $key->last_used_at?->toDateTimeImmutable(),
            $key->last_used_ip,
            $clientIp,
            (int) config('api-keys.usage_throttle_seconds', ApiKeyUsageService::DEFAULT_THROTTLE_SECONDS),
            (bool) config('api-keys.usage_bypass_throttle_on_ip_change', true),
        )) {
            return;
        }

        $key->forceFill([
            'last_used_at' => $now,
            'last_used_ip' => $clientIp,
        ])->saveQuietly();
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

    private function isRestApi(Request $request): bool
    {
        return $request->is('api/*');
    }

    private function invalidToken(Request $request, string $message): Response
    {
        $clientIp = $request->ip();

        // countFailure returns false once the bucket is full (including this hit).
        if (! $this->failedAttempts->countFailure($clientIp)) {
            return $this->failedAttemptsExceeded($request, $clientIp);
        }

        return $this->refuse(
            $request,
            $message,
            401,
            -32001,
            ContractErrorCodeEnum::Unauthenticated,
            'invalid_token',
        );
    }

    private function failedAttemptsExceeded(Request $request, ?string $clientIp): Response
    {
        $retryAfterSeconds = max(1, $this->failedAttempts->availableIn($clientIp));

        $response = $this->refuse(
            $request,
            'Too many authentication attempts.',
            429,
            -32029,
            ContractErrorCodeEnum::RateLimited,
            null,
        );
        $response->headers->set('Retry-After', (string) $retryAfterSeconds);
        $response->headers->set('X-RateLimit-Limit', (string) $this->failedAttempts->maxPerMinute());
        $response->headers->set('X-RateLimit-Remaining', '0');

        return $response;
    }

    private function insufficientScope(Request $request, string $message, string $scope): Response
    {
        return $this->refuse(
            $request,
            $message,
            403,
            -32003,
            ContractErrorCodeEnum::AbilityMissing,
            'insufficient_scope',
            $scope,
        );
    }

    /** Counted like an invalid token, so the limiter tells no secret of this key from another. */
    private function ipNotAllowed(Request $request): Response
    {
        $clientIp = $request->ip();

        if (! $this->failedAttempts->countFailure($clientIp)) {
            return $this->failedAttemptsExceeded($request, $clientIp);
        }

        return $this->forbidden($request, 'API key is not allowed from this IP address.');
    }

    private function forbidden(Request $request, string $message): Response
    {
        return $this->refuse(
            $request,
            $message,
            403,
            -32003,
            ContractErrorCodeEnum::Forbidden,
            null,
        );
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

        $data = ['error' => $code->value];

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
                'message' => $message,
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
