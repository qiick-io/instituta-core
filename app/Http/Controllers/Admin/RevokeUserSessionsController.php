<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Requests\Admin\RevokeUserSessionsRequest;
use App\Models\User;
use App\Services\Mcp\McpOAuthStepUpService;
use Illuminate\Http\Response;

/** Administrators revoke sessions and independent MCP credentials as one account action. */
final class RevokeUserSessionsController
{
    public function __invoke(RevokeUserSessionsRequest $request, User $user, McpOAuthStepUpService $stepUp, RevokeBrowserSessionsAction $revoke): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $stepUp->ensureConfirmed($request, $actor, 'sessions.admin-revoke', $user->public_id);
        abort_unless($revoke->execute($user, null, $actor), 409, __('Browser sessions were revoked. Connected app revocation is incomplete.'));

        return response()->noContent();
    }
}
