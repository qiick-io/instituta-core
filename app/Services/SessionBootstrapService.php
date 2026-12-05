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
 * authenticated user changes so a sticky scoped instance never serves another principal.
 */
final class SessionBootstrapService
{
    private ?SessionBootstrapData $resolved = null;

    private int|string|null $resolvedUserId = null;

    public function __construct(
        private readonly SessionPerimeterService $sessions,
    ) {}

    public function forRequest(Request $request): SessionBootstrapData
    {
        $user = $request->user();
        $userId = $user instanceof User ? $user->getAuthIdentifier() : null;

        if ($this->resolved instanceof SessionBootstrapData && $this->resolvedUserId === $userId) {
            return $this->resolved;
        }

        $this->resolvedUserId = $userId;

        if (! $user instanceof User) {
            return $this->resolved = new SessionBootstrapData(null, null, [], null);
        }

        $principal = $this->sessions->personPrincipal($user);

        if ($principal === null) {
            return $this->resolved = new SessionBootstrapData(null, null, [], null);
        }

        $scopes = $this->sessions->visibleScopes($principal);
        $perimeter = $this->sessions->resolve($request, $principal, $scopes);

        return $this->resolved = new SessionBootstrapData(
            $principal,
            $perimeter,
            $scopes,
            $perimeter === null ? null : $this->sessions->labelFor($perimeter),
        );
    }
}
