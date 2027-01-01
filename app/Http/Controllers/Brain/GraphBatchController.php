<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Services\BrainGraphService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Continues the web graph using the current session's perimeter on every read. */
final class GraphBatchController extends Controller
{
    public function __invoke(Request $request, SessionPerimeterService $sessions, BrainGraphService $graph): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'uuid'],
            'after' => ['nullable', 'uuid'],
        ]);
        $perimeter = $sessions->requirePerimeter($request);
        abort_unless($perimeter->scopeId === $validated['scope'], 409);

        return response()->json($graph->streamBatch($perimeter, $validated['after'] ?? null), headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
