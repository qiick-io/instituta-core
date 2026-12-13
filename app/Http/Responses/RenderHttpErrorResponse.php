<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\Request;
use Inertia\DeferProp;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Web 403 / 404 / 500 / 503 as one Inertia error page (app-ui `error-pages.md`).
 *
 * Guests on a 404 are sent to login so a missing URL does not reveal what exists.
 * JSON / API clients keep Laravel's default payload.
 *
 * Copied from signaculum-core `RenderHttpErrorResponse` (Instituta has no branding routes).
 */
final class RenderHttpErrorResponse
{
    /**
     * @var list<int>
     */
    private const RENDERABLE_STATUSES = [403, 404, 500, 503];

    public static function render(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $status = $exception->getStatusCode();

        if (! in_array($status, self::RENDERABLE_STATUSES, true)) {
            return null;
        }

        if (self::shouldUseDefaultResponse($request)) {
            return null;
        }

        if ($status === 500 && app()->hasDebugModeEnabled()) {
            return null;
        }

        if ($status === 404 && $request->user() === null) {
            return redirect()->guest(route('login'));
        }

        self::shareInertiaProps($request);

        $homeUrl = $request->user() !== null
            ? route('dashboard')
            : route('login');

        return Inertia::render('errors/error-page', [
            'status' => $status,
            'homeUrl' => $homeUrl,
        ])->toResponse($request)->setStatusCode($status);
    }

    /**
     * Share HandleInertiaRequests props so AppLayout has auth after a model-binding 404.
     *
     * Deferred props resolve now: Inertia would load them with a GET of the
     * failed request's URL, which for a POST is another request. On the MCP
     * OAuth consent endpoint that GET is a new, refused authorization.
     */
    private static function shareInertiaProps(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        Inertia::share(array_map(
            static fn (mixed $property): mixed => $property instanceof DeferProp ? static fn (): mixed => $property() : $property,
            app(HandleInertiaRequests::class)->share($request),
        ));
    }

    private static function shouldUseDefaultResponse(Request $request): bool
    {
        return $request->is('api/*')
            || $request->is('mcp')
            || $request->is('mcp/*')
            || $request->expectsJson();
    }
}
