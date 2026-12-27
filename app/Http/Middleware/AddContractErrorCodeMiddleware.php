<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\LessonDraftRateLimitedException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every REST error carries a stable `error` next to its `message` (fleet core hardening).
 * Responses that set a specific error keep it; the others (validation, throttling, missing
 * routes, framework errors) get the default of their HTTP status, so an agent can always
 * branch on `error`.
 */
final class AddContractErrorCodeMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $retryAfter = $request->attributes->get(LessonDraftRateLimitedException::REQUEST_ATTRIBUTE);
        if ($request->is('mcp') && is_int($retryAfter)) {
            $response->setStatusCode(429);
            $response->headers->set('Retry-After', (string) $retryAfter);
        }

        if (! $request->is('api', 'api/*') && ! $request->is('mcp') && ! $request->is('mcp/*')) {
            return $response;
        }

        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $payload = $response->getData(true);

        if (! is_array($payload) || array_key_exists('error', $payload) || array_key_exists('jsonrpc', $payload)) {
            return $response;
        }

        $payload['error'] = ContractErrorCodeEnum::forStatus($response->getStatusCode())->value;

        return $response->setData($payload);
    }
}
