<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ai\ExplainProposalRequest;
use App\Models\User;
use App\Services\Ai\ProposalExplanationService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Throwable;

/** "Explain with AI" on a proposal (#784): text for the page, never a decision. */
final class ProposalExplanationController extends Controller
{
    public function __invoke(ExplainProposalRequest $request, string $proposal, SessionPerimeterService $sessions, ProposalExplanationService $explanations): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($proposal), 404);
        $perimeter = $sessions->requirePerimeter($request)->forAgent();

        try {
            $explanation = $explanations->explain($user, $perimeter, $proposal);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => __('The explanation could not be written.')], 502);
        }

        abort_if($explanation === null, 404);

        return response()->json(['explanation' => $explanation]);
    }
}
