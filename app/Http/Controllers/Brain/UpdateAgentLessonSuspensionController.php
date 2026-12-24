<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\UpdateAgentLessonSuspensionAction;
use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\UpdateAgentLessonSuspensionRequest;
use App\Models\User;
use App\Services\LessonReviewScopeService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;

/** Handles the suspension control on a published lesson review. */
final class UpdateAgentLessonSuspensionController extends Controller
{
    public function __invoke(UpdateAgentLessonSuspensionRequest $request, string $proposal, SessionPerimeterService $sessions, LessonReviewScopeService $scope, UpdateAgentLessonSuspensionAction $update): RedirectResponse
    {
        $reviewer = $request->user('web');
        abort_unless($reviewer instanceof User, 403);
        try {
            $update->execute(
                $scope->forPage($sessions->requirePerimeter($request), $proposal), $proposal, $reviewer, $request->boolean('is_suspended'), $request->validated('lesson_review_hash'),
                $request->has('is_lesson_removing_check') ? $request->boolean('is_lesson_removing_check') : null,
                $request->validated('note'),
            );
        } catch (ContractException $exception) {
            return back()->withErrors(['lesson_review_hash' => $exception->getMessage()]);
        }

        return to_route('review.proposals.show', $proposal);
    }
}
