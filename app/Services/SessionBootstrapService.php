<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\SessionBootstrapData;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Resolves the signed-in person's principal, visible scopes and session perimeter once per
 * request so Inertia share and page controllers do not re-run the same grant work.
 *
 * Bound as a scoped container service (no mutable static state). Re-resolves when the
 * authenticated user or the remembered session scope changes, so a sticky scoped instance
 * never serves another principal or a stale switcher selection.
 */
final class SessionBootstrapService
{
    private ?SessionBootstrapData $resolved = null;

    private ?Request $resolvedRequest = null;

    private int|string|null $resolvedUserId = null;

    private ?string $resolvedSessionFingerprint = null;

    public function __construct(
        private readonly SessionPerimeterService $sessions,
    ) {}

    public function forRequest(Request $request): SessionBootstrapData
    {
        // A routing error can evaluate deferred Inertia props before the session middleware runs.
        if (! $request->hasSession()) {
            return new SessionBootstrapData(null, null, [], null);
        }

        $user = $request->user();
        $userId = $user instanceof User ? $user->getAuthIdentifier() : null;
        $sessionFingerprint = $this->sessionFingerprint($request);

        if (
            $this->resolved instanceof SessionBootstrapData
            && $this->resolvedRequest === $request
            && $this->resolvedUserId === $userId
            && $this->resolvedSessionFingerprint === $sessionFingerprint
        ) {
            return $this->resolved;
        }

        $this->resolvedRequest = $request;
        $this->resolvedUserId = $userId;
        $this->resolvedSessionFingerprint = $sessionFingerprint;

        if (! $user instanceof User) {
            return $this->resolved = new SessionBootstrapData(null, null, [], null);
        }

        $principal = $this->sessions->personPrincipal($user);

        if ($principal === null) {
            return $this->resolved = new SessionBootstrapData(null, null, [], null);
        }

        $scopes = $this->sessions->visibleScopes($principal);
        $perimeter = $this->sessions->resolve($request, $principal, $scopes);
        $this->resolvedSessionFingerprint = $this->sessionFingerprint($request);

        return $this->resolved = new SessionBootstrapData(
            $principal,
            $perimeter,
            $scopes,
            $perimeter === null ? null : $this->sessions->labelFor($perimeter),
        );
    }

    private function sessionFingerprint(Request $request): string
    {
        return (string) $request->session()->get(SessionPerimeterService::SESSION_SCOPE_TYPE, '')
            .':'
            .(string) $request->session()->get(SessionPerimeterService::SESSION_SCOPE_ID, '');
    }
}
