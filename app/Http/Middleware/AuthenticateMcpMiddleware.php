<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\McpOAuth\Http\Middleware\McpBearerAuthenticationMiddleware;
use Qiick\McpOAuth\McpOAuthServer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Selects the OAuth-capable admission path when enabled and binds the Access actor for dispatch.
 */
final readonly class AuthenticateMcpMiddleware
{
    public function __construct(
        private McpOAuthServer $oauth,
        private AuthenticateApiKeyMiddleware $apiKeys,
        private AccessContext $context,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->oauth->isEnabled()) {
            return $this->apiKeys->handle($request, $next);
        }

        return app(McpBearerAuthenticationMiddleware::class)->handle($request, function (Request $authenticated) use ($next): Response {
            $key = $authenticated->attributes->get('instituta.api_key');
            abort_unless($key instanceof ApiKey, 401);

            $kind = $key->oauth_client_id === null ? ActorKindEnum::ApiKey : ActorKindEnum::OAuthGrant;
            $this->context->push(new ActorContextData($kind, null, $key->id));

            try {
                return $next($authenticated);
            } finally {
                $this->context->pop();
            }
        });
    }
}
