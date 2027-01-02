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
use Inertia\Support\SessionKey;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Web errors as one Inertia error page (app-ui `error-pages.md`, excubia-app `ErrorPageResponse`).
 *
 * Full page loads render it for 403 / 404 / 500 / 503. An Inertia request gets it for every error
 * status, because Inertia shows any other response in a modal. Guests on a 404 are sent to login so
 * a missing URL does not reveal what exists. An expired session (419) goes back with a toast.
 * JSON / API clients keep Laravel's default payload. The page never carries session flash.
 */
final class RenderHttpErrorResponse
{
    /**
     * Statuses the page has copy for. Another status keeps its HTTP code and shows the nearest copy.
     *
     * @var list<int>
     */
    private const RENDERABLE_STATUSES = [403, 404, 500, 503];

    private const int SESSION_EXPIRED = 419;

    /** Flash the page holds back: Inertia flash (a new API key, toasts) and the shared notification strings. */
    private const array HELD_BACK_FLASH = [SessionKey::FLASH_DATA, 'success', 'error', 'warning'];

    /** The identity challenge (RequireIdentityConfirmationMiddleware) that the client retries after confirmation. */
    private const int IDENTITY_CHALLENGE = 423;

    public static function render(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $status = $exception->getStatusCode();

        if (self::shouldUseDefaultResponse($request)) {
            return null;
        }

        if ($status === self::SESSION_EXPIRED && $request->hasSession()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your session expired. Try again.')]);
            $destination = self::sameOriginPreviousUrl($request);
            if ($request->user() !== null) {
                return redirect()->to($destination, Response::HTTP_SEE_OTHER);
            }

            // A guest goes straight to sign-in: a protected page would redirect again and drop the toast.
            if ($destination !== route('login')) {
                redirect()->setIntendedUrl($destination);
            }

            return redirect()->to(route('login'), Response::HTTP_SEE_OTHER);
        }

        if (! self::isPageStatus($status, $request) || ($status === 500 && app()->hasDebugModeEnabled())) {
            return null;
        }

        if ($status === 404 && $request->user() === null) {
            return redirect()->guest(route('login'));
        }

        try {
            self::shareInertiaProps($request);

            $page = self::page($request, $status, $request->user() !== null ? route('dashboard') : route('login'));
        } catch (Throwable) {
            // The shared props read the database, which may be what failed. A full page load keeps
            // Laravel's page: the root view reads settings and could wait on the same database.
            if (! $request->headers->has('X-Inertia')) {
                return null;
            }

            $page = self::withoutSharedProps($request, $status);
        }

        // Keep Retry-After and the rate-limit headers of a 429 or 503.
        $page->headers->add($exception->getHeaders());

        return $page;
    }

    /**
     * Last resort for an Inertia request whose error response is not an Inertia page (an exception's
     * own HTML, or a renderer above that failed): Inertia would show it in a modal.
     */
    public static function forInertia(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();
        if (! $request->headers->has('X-Inertia') || $response->headers->has('X-Inertia') || $response->isRedirection()
            || $response->headers->has('X-Inertia-Location') || self::shouldUseDefaultResponse($request)
            || ! self::isPageStatus($status, $request) || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            $page = self::withoutSharedProps($request, $status);
            foreach (['Retry-After', 'Cache-Control', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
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

    private static function isPageStatus(int $status, Request $request): bool
    {
        return in_array($status, self::RENDERABLE_STATUSES, true)
            || ($request->headers->has('X-Inertia') && $status >= 400 && $status !== self::IDENTITY_CHALLENGE);
    }

    /** The status whose copy the page shows: the nearest of the four it has. */
    private static function copyStatus(int $status): int
    {
        return match (true) {
            in_array($status, self::RENDERABLE_STATUSES, true) => $status,
            $status === Response::HTTP_TOO_MANY_REQUESTS => 503,
            $status === Response::HTTP_UNAUTHORIZED => 403,
            $status >= 500 => 500,
            default => 404,
        };
    }

    /**
     * Without any session flash: an error page must not show or use up a message meant for the next
     * page, such as a new API key. The flash stays in the session for the page after the error.
     *
     * @param  array<string, mixed>  $props
     */
    private static function page(Request $request, int $status, string $homeUrl, array $props = []): Response
    {
        $session = $request->hasSession() ? $request->session() : null;
        $flash = $session?->get(SessionKey::FLASH_DATA);
        $session?->forget(SessionKey::FLASH_DATA);

        try {
            $response = Inertia::render('errors/error-page', [
                ...$props,
                // The legacy success / error / warning strings that HandleInertiaRequests shares.
                ...(Inertia::getShared('flash') !== null ? ['flash' => []] : []),
                'status' => self::copyStatus($status),
                'homeUrl' => $homeUrl,
                'buildId' => app(AppBuildService::class)->current()['id'] ?? null,
                // A retry repeats the request as a GET, which only a page visit survives.
                'isRetryable' => $request->isMethod('GET') || $request->isMethod('HEAD'),
            ])->toResponse($request)->setStatusCode($status);
        } finally {
            if ($session !== null) {
                if ($flash !== null) {
                    $session->put(SessionKey::FLASH_DATA, $flash);
                }

                // Keep only what this page held back, for the next page. Validation errors already went out in
                // the props and must age out as usual.
                $session->keep(array_values(array_filter(self::HELD_BACK_FLASH, $session->has(...))));
            }
        }

        $response->headers->set('Vary', 'X-Inertia');

        return $response;
    }

    /** The page the person came from on this site, never a foreign Referer; else the dashboard or sign-in. */
    private static function sameOriginPreviousUrl(Request $request): string
    {
        $previous = url()->previous();
        $isSameOrigin = parse_url($previous, PHP_URL_SCHEME) === $request->getScheme()
            && parse_url($previous, PHP_URL_HOST) === $request->getHost()
            && (parse_url($previous, PHP_URL_PORT) ?? ($request->isSecure() ? 443 : 80)) === $request->getPort();

        return $isSameOrigin ? $previous : route($request->user() !== null ? 'dashboard' : 'login');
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
