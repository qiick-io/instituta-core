<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/** Reject stale browser authentication before evaluating application permissions. */
final class EnsureActiveBrowserSessionMiddleware
{
    public const string VERSION = 'auth.browser_session_version';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = $guard->user();

        if ($user instanceof User && (! $user->is_active
            || $request->session()->get(self::VERSION) !== $user->browser_session_version)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            if ($request->headers->has(Header::INERTIA)) {
                return to_route('login', status: Response::HTTP_SEE_OTHER);
            }

            abort(403);
        }

        $response = $next($request);

        // The verifier may end this session after the request passes the initial guard check.
        if ($user instanceof User && $request->headers->has(Header::INERTIA)
            && $request->routeIs('access.step-up.verify', 'access.step-up.callback', 'password.confirm.store', 'passkey.confirm')
            && $guard->guest()) {
            return to_route('login', status: Response::HTTP_SEE_OTHER);
        }

        return $response;
    }
}
