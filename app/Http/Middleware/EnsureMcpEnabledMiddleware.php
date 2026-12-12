<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses HTTP MCP before checking credentials if the product disables the route.
 */
final class EnsureMcpEnabledMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('instituta.mcp.enabled')) {
            return response()->json([
                'jsonrpc' => '2.0',
                'error' => [
                    'code' => -32000,
                    'message' => 'MCP is disabled.',
                ],
            ], 404);
        }

        return $next($request);
    }
}
