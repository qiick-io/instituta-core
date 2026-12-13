<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SettingsRepositoryService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The assistant is off until an admin turns it on (Settings → AI → Models, #203): nothing calls a
 * provider before that. The status endpoint stays open so the UI can say how to configure it.
 */
final readonly class EnsureAiAssistantEnabledMiddleware
{
    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->isAiAssistantEnabled()) {
            return response()->json([
                'message' => __('The assistant is off. An admin can turn it on in Settings → AI → Models.'),
            ], 503);
        }

        return $next($request);
    }
}
