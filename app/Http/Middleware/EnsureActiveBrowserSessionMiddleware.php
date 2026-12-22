<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

        if ($guard instanceof SessionGuard && $user instanceof User && (! $user->is_active
            || $request->session()->get(self::VERSION) !== $user->browser_session_version)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403);
        }

        return $next($request);
    }
}
