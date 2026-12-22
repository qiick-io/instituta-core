<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\GraphExpandRequest;
use App\Models\Item;
use App\Services\BrainGraphService;
use App\Services\BrainReadingService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Linked neighbours of one graph node, loaded when the reader expands it. Same perimeter and
 * policy checks as the graph preview; 404 outside the perimeter.
 */
final class GraphExpandController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainReadingService $reading,
        private readonly BrainGraphService $graph,
    ) {}

    public function __invoke(GraphExpandRequest $request, string $item): JsonResponse
    {
        $perimeter = $this->sessions->requirePerimeter($request);

        Gate::authorize('viewAny', Item::class);

        $itemModel = $this->reading->find($perimeter, $item);
        abort_if($itemModel === null, 404);
        Gate::authorize('view', $itemModel);

        return response()->json($this->graph->expand($perimeter, $itemModel, $request->shownIds()));
    }
}
