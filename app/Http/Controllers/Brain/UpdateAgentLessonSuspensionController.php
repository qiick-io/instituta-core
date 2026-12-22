<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\UpdateAgentLessonSuspensionAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\UpdateAgentLessonSuspensionRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;

/** Handles the suspension control on a published lesson review. */
final class UpdateAgentLessonSuspensionController extends Controller
{
    public function __invoke(UpdateAgentLessonSuspensionRequest $request, string $proposal, SessionPerimeterService $sessions, UpdateAgentLessonSuspensionAction $update): RedirectResponse
    {
        $reviewer = $request->user('web');
        abort_unless($reviewer instanceof User, 403);
        $update->execute($sessions->requirePerimeter($request), $proposal, $reviewer, $request->boolean('is_suspended'));

        return to_route('review.proposals.show', $proposal);
    }
}
