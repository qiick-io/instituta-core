<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\AcceptInvitationController;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a new invitee without credentials on the invitation enrollment routes.
 */
final class EnsureInvitationEnrollmentCompletedMiddleware
{
    /**
     * @var list<string>
     */
    private const EXEMPT_ROUTE_NAMES = [
        'logout',
        'invitations.accept',
        'invitations.accept.store',
        'invitations.password',
        'invitations.passkey',
        'invitations.passkey.store',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'login',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $enrollmentToken = $request->session()->get(AcceptInvitationController::ENROLLMENT_SESSION_KEY);

        if (! $user instanceof User || ! is_string($enrollmentToken) || $enrollmentToken === '') {
            return $next($request);
        }

        if (in_array($request->route()?->getName(), self::EXEMPT_ROUTE_NAMES, true)) {
            return $next($request);
        }

        $hasPassword = $user->password !== null && $user->password !== '';
        $hasPasskey = $user->passkeys()->exists();

        if ($hasPassword || $hasPasskey) {
            return $next($request);
        }

        return redirect()->route('invitations.accept', ['token' => $enrollmentToken]);
    }
}
