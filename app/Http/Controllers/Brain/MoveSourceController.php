<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\MoveSourceAction;
use App\Brain\Enums\ScopeTypeEnum;
use App\Http\Requests\Brain\MoveSourceRequest;
use App\Models\Source;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Source moves are available from the human Sources settings only. */
final class MoveSourceController
{
    public function __invoke(MoveSourceRequest $request, Source $source, SessionPerimeterService $sessions, MoveSourceAction $move): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $isQueued = $move->execute(
            $actor,
            $sessions->requirePerimeter($request),
            $source,
            ScopeTypeEnum::from($request->validated('scope_type')),
            $request->validated('scope_id'),
            $request->validated('from_scope_id'),
            $request->boolean('keep_sharing'),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __($isQueued ? 'sources.move_queued' : 'sources.moved'),
        ]);

        return to_route('repositories.index');
    }
}
