<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\DeferProp;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Web 403 / 404 / 500 / 503 as one Inertia error page (app-ui `error-pages.md`).
 *
 * Guests on a 404 are sent to login so a missing URL does not reveal what exists.
 * JSON / API clients keep Laravel's default payload.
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
     * The same page for an exception nobody handled. Whatever broke the request can break this page
     * too, so a failure here falls back to Laravel's own page.
     */
    public static function renderUnexpected(Throwable $exception, Request $request): ?Response
    {
        if ($exception instanceof HttpExceptionInterface || $exception instanceof HttpResponseException
            || $exception instanceof AuthenticationException || $exception instanceof ValidationException) {
            return null;
        }

        try {
            return self::render(new HttpException(500, previous: $exception), $request);
        } catch (Throwable) {
            return null;
        }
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
        return $request->routeIs('branding.show')
            || $request->is('api', 'api/*')
            || $request->is('mcp')
            || $request->is('mcp/*')
            || $request->expectsJson();
    }
}
