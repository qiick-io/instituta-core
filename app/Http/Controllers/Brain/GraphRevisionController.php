<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Services\GraphRevisionService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lets the browser reuse a graph it kept in memory when the brain has not changed since. */
final class GraphRevisionController extends Controller
{
    public function __invoke(Request $request, SessionPerimeterService $sessions, GraphRevisionService $revisions): JsonResponse
    {
        $validated = $request->validate(['scope' => ['required', 'uuid']]);
        $perimeter = $sessions->requirePerimeter($request);
        abort_unless($perimeter->scopeId === $validated['scope'], 409);

        return response()->json(['revision' => $revisions->revision($perimeter)], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
