<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\EndAgentLessonAction;
use App\Actions\ReportLessonContradictionAction;
use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\EndAgentLessonRequest;
use App\Models\User;
use App\Services\LessonReviewScopeService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Closes a published lesson, or reports that it contradicts a rule. */
final class EndAgentLessonController extends Controller
{
    public function __invoke(EndAgentLessonRequest $request, string $proposal, SessionPerimeterService $sessions, LessonReviewScopeService $scope, EndAgentLessonAction $end, ReportLessonContradictionAction $report): RedirectResponse
    {
        $reviewer = $request->user('web');
        abort_unless($reviewer instanceof User, 403);
        $perimeter = $scope->forPage($sessions->requirePerimeter($request), $proposal);
        $ending = $request->ending();
        try {
            $ending === null
                ? $report->execute($perimeter, $proposal, $reviewer, $request->validated('reference'))
                : $end->execute($perimeter, $proposal, $reviewer, $ending);
        } catch (ContractException $exception) {
            return back()->withErrors(['decision' => $exception->getMessage()]);
        }

        if ($ending === null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Contradiction reported.')]);
        }

        return to_route('review.proposals.show', $proposal);
    }
}
