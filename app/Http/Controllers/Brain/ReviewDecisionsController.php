<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\ConfirmReviewDecisionsAction;
use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Brain\ConfirmReviewDecisionsRequest;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\ReviewDecisionSetService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The page where a person confirms the decisions their agent prepared (#784). The link itself gives no access. */
final class ReviewDecisionsController extends Controller
{
    public function show(Request $request, ReviewDecisionSet $decisionSet, ReviewDecisionSetService $sets, InstitutaStepUpService $stepUp): Response
    {
        $person = $request->user();
        abort_unless($person instanceof User && $decisionSet->user_id === $person->id, 404);
        // Staff acting as this person can neither open nor confirm what their agent prepared.
        abort_unless($stepUp->allowsBrowserSession($request), 403);

        return Inertia::render('brain/review-decisions', ['decisionSet' => $sets->page($decisionSet, $person)]);
    }

    public function confirm(ConfirmReviewDecisionsRequest $request, ReviewDecisionSet $decisionSet, ConfirmReviewDecisionsAction $confirm): RedirectResponse
    {
        $person = $request->user('web');
        abort_unless($person instanceof User, 401);

        try {
            $confirm->execute(
                $decisionSet, $person, $request->validated('entry_ids'),
                $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $request->route()?->getName(),
            );
        } catch (ContractException $exception) {
            return back()->withErrors(['entry_ids' => __($exception->getMessage())]);
        }

        return to_route('review.decisions.show', $decisionSet);
    }
}
