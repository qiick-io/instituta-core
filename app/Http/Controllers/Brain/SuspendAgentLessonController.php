<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\SuspendAgentLessonAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\SuspendAgentLessonRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;

/** Handles the suspension control on a published lesson review. */
final class SuspendAgentLessonController extends Controller
{
    public function __invoke(SuspendAgentLessonRequest $request, string $proposal, SessionPerimeterService $sessions, SuspendAgentLessonAction $suspend): RedirectResponse
    {
        $reviewer = $request->user('web');
        abort_unless($reviewer instanceof User, 403);
        $suspend->execute($sessions->requirePerimeter($request), $proposal, $reviewer);

        return to_route('review.proposals.show', $proposal);
    }
}
