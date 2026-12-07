<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Data\SourceAccessRequestData;
use App\Http\Requests\Brain\CheckSourceAccessRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use App\Services\SourceOnboardingService;
use Illuminate\Http\JsonResponse;

/** Confirms access before a source draft is reviewed. */
final class SourceAccessController
{
    public function __invoke(CheckSourceAccessRequest $request, SessionPerimeterService $sessions, SourceOnboardingService $onboarding): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return response()->json($onboarding->check(
            $sessions->requirePerimeter($request),
            $actor,
            SourceAccessRequestData::fromValidated($request->validated()),
        ));
    }
}
