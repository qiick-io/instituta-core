<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\HandleInertiaRequests;
use App\Services\AppBuildService;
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
 * Web 403 / 404 / 500 / 503 as one Inertia error page (app-ui `error-pages.md`, excubia-app `ErrorPageResponse`).
 *
 * Guests on a 404 are sent to login so a missing URL does not reveal what exists. An expired
 * session (419) goes back with a toast. JSON / API clients keep Laravel's default payload.
 * An Inertia request never gets a plain HTML or text error: Inertia would show it in a modal.
 */
final class RenderHttpErrorResponse
{
    /**
     * @var list<int>
     */
    private const RENDERABLE_STATUSES = [403, 404, 500, 503];

    private const int SESSION_EXPIRED = 419;

    public static function render(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $status = $exception->getStatusCode();

        if (self::shouldUseDefaultResponse($request)) {
            return null;
        }

        if ($status === self::SESSION_EXPIRED && $request->hasSession()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your session expired. Try again.')]);

            return redirect()->back(Response::HTTP_SEE_OTHER);
        }

        if (! in_array($status, self::RENDERABLE_STATUSES, true)) {
            return null;
        }

        if ($status === 500 && app()->hasDebugModeEnabled()) {
            return null;
        }

        if ($status === 404 && $request->user() === null) {
            return redirect()->guest(route('login'));
        }

        try {
            self::shareInertiaProps($request);

            return self::page($request, $status, $request->user() !== null ? route('dashboard') : route('login'));
        } catch (Throwable) {
            // The shared props read the database, which may be what failed. A full page load keeps
            // Laravel's page: the root view reads settings and could wait on the same database.
            return $request->headers->has('X-Inertia') ? self::withoutSharedProps($request, $status) : null;
        }
    }

    /**
     * Last resort for an Inertia request whose error response is not an Inertia page (an exception's
     * own HTML, or a renderer above that failed): Inertia would show it in a modal.
     */
    public static function forInertia(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();
        if (! $request->headers->has('X-Inertia') || $response->headers->has('X-Inertia') || self::shouldUseDefaultResponse($request)
            || ! in_array($status, self::RENDERABLE_STATUSES, true) || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            $page = self::withoutSharedProps($request, $status);
            foreach (['Retry-After', 'Cache-Control'] as $header) {
                if ($response->headers->has($header)) {
                    $page->headers->set($header, $response->headers->get($header));
                }
            }

            return $page;
        } catch (Throwable) {
            return $response;
        }
    }

    /** The guest-layout page with no props that read the session user, settings or database. */
    public static function withoutSharedProps(Request $request, int $status): Response
    {
        Inertia::flushShared();

        return self::page($request, $status, route('login'), ['locale' => app()->getLocale(), 'name' => config()->string('app.name')]);
    }

    /** @param array<string, mixed> $props */
    private static function page(Request $request, int $status, string $homeUrl, array $props = []): Response
    {
        $response = Inertia::render('errors/error-page', [
            ...$props,
            'status' => $status,
            'homeUrl' => $homeUrl,
            'buildId' => app(AppBuildService::class)->current()['id'] ?? null,
        ])->toResponse($request)->setStatusCode($status);
        $response->headers->set('Vary', 'X-Inertia');

        return $response;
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
