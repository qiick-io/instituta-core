<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\ReconnectSourceAction;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Brain\ReconnectSourceRequest;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainSourcesService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;

/** Applies an access check to an existing source and retries its sync. */
final class ReconnectSourceController
{
    public function __invoke(ReconnectSourceRequest $request, Source $source, SessionPerimeterService $sessions, ReconnectSourceAction $reconnect): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $reconnect->execute($source, $sessions->requirePerimeter($request), $actor, $request->string('access_receipt')->toString(), $request->validated('git_credential_id'),
            $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $request->route()?->getName());
        $request->session()->put(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY, $source->id);

        return to_route('repositories.index');
    }
}
