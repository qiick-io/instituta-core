<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Qiick\McpOAuth\Contracts\ConsentStepUpContract;

/** Requires proof consumption around the package controller that applies the same consent draft. */
final class McpConsentConfirmationService implements ConsentStepUpContract
{
    public function ensureConfirmed(Request $request, Authenticatable $user, string $purpose, string $target): void
    {
        $route = match ($purpose) {
            'mcp-oauth.approve' => 'passport.authorizations.approve',
            'mcp-oauth.admin-revoke' => 'mcp-oauth.admin.grants.destroy',
            default => null,
        };

        abort_unless($route !== null && $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $route
            && $user->getAuthIdentifier() === $request->user('web')?->getAuthIdentifier(), 423);
    }
}
