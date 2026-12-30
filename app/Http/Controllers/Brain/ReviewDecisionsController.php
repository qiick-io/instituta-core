<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\CancelReviewDecisionsAction;
use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\PrepareBrowserReviewDecisionsAction;
use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Brain\ConfirmReviewDecisionsRequest;
use App\Http\Requests\Brain\StoreReviewDecisionsRequest;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\ReviewDecisionSetService;
use App\Services\SessionPerimeterService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/** The page where a person confirms the decisions their agent prepared (#784) or they selected under Review (#841). The link itself gives no access. */
final class ReviewDecisionsController extends Controller
{
    /** Collects the selected proposals and lessons into a set and opens it. The next page names each one left out, with its reason. */
    public function store(StoreReviewDecisionsRequest $request, SessionPerimeterService $sessions, PrepareBrowserReviewDecisionsAction $prepare): RedirectResponse
    {
        $person = $request->user('web');
        abort_unless($person instanceof User, 401);

        $isArchiving = $request->isArchiving();
        try {
            ['set' => $set, 'left_out' => $leftOut] = $prepare->execute($sessions->requirePerimeter($request), $person, $request->decisions());
        } catch (ContractException $exception) {
            return back()->withErrors([($isArchiving ? 'gap_ids' : 'proposal_ids') => __($exception->getMessage())]);
        }

        $response = $set === null ? back()->withErrors(Arr::prependKeysWith($leftOut, 'refused.')) : to_route('review.decisions.show', $set);

        return $response->with($isArchiving ? ReviewDecisionSetService::GAP_LEFT_OUT_SESSION_KEY : ReviewDecisionSetService::LEFT_OUT_SESSION_KEY, $leftOut);
    }

    public function show(Request $request, ReviewDecisionSet $decisionSet, ReviewDecisionSetService $sets, InstitutaStepUpService $stepUp, SessionPerimeterService $sessions): Response
    {
        $person = $request->user();
        abort_unless($person instanceof User && $decisionSet->user_id === $person->id, 404);
        // Staff acting as this person can neither open nor confirm what their agent prepared.
        abort_unless($stepUp->allowsBrowserSession($request), 403);

        return Inertia::render('brain/review-decisions', [
            'decisionSet' => fn (): array => $sets->page($decisionSet, $person),
            'leftOut' => function () use ($request, $sessions, $sets): array {
                $reasons = $request->session()->get(ReviewDecisionSetService::LEFT_OUT_SESSION_KEY, []);
                $gapReasons = $request->session()->get(ReviewDecisionSetService::GAP_LEFT_OUT_SESSION_KEY, []);
                $perimeter = $reasons === [] && $gapReasons === [] ? null : $sessions->optionalPerimeter($request);

                return $perimeter === null ? [] : [...$sets->leftOut($perimeter, $reasons), ...$sets->leftOut($perimeter, $gapReasons, isGap: true)];
            },
        ]);
    }

    public function confirm(ConfirmReviewDecisionsRequest $request, ReviewDecisionSet $decisionSet, ConfirmReviewDecisionsAction $confirm): RedirectResponse
    {
        $person = $request->user('web');
        abort_unless($person instanceof User, 401);

        try {
            $confirm->execute(
                $decisionSet, $person, $request->validated('entry_ids'),
                $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $request->route()?->getName(),
                $request->lessonAnswers(),
            );
        } catch (ContractException $exception) {
            return back()->withErrors(['entry_ids' => __($exception->getMessage())]);
        }

        return to_route('review.decisions.show', $decisionSet);
    }

    /** "I did not ask for this": stops the unconfirmed list. Nothing is applied. */
    public function cancel(Request $request, ReviewDecisionSet $decisionSet, CancelReviewDecisionsAction $cancel, InstitutaStepUpService $stepUp): RedirectResponse
    {
        $person = $request->user('web');
        abort_unless($person instanceof User && $decisionSet->user_id === $person->id, 404);
        abort_unless($stepUp->allowsBrowserSession($request), 403);
        $cancel->execute($decisionSet, $person);

        return to_route('review.decisions.show', $decisionSet);
    }
}
