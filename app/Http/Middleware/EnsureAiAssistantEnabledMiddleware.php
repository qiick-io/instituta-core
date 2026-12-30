<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Ai\AiProviderStatusService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The assistant is off until the environment configures a provider and an admin turns it on
 * (Settings → AI → Models, #203): nothing calls a provider before both. The status endpoint stays open so the UI can say how to configure it.
 */
final readonly class EnsureAiAssistantEnabledMiddleware
{
    public function __construct(private AiProviderStatusService $status) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->status->isAvailable()) {
            return response()->json([
                'message' => __('The assistant is off. It needs an AI provider in the instance configuration and the switch in Settings → AI → Models.'),
            ], 503);
        }

        return $next($request);
    }
}
