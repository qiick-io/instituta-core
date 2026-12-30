<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Services\BrainAreaService;
use App\Services\BrainGraphService;
use App\Services\BrainReadingService;
use App\Services\BrainSourcesService;
use App\Services\BrainTreeService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The brain as files (#253): the file tree of the perimeter and, when one is open, the item's
 * reading view next to it. Replaces the Map, Tree and Reading pages.
 */
final class ExplorerController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainTreeService $tree,
        private readonly BrainReadingService $reading,
        private readonly BrainGraphService $graph,
        private readonly BrainSourcesService $sources,
        private readonly BrainAreaService $areaNames,
    ) {}

    public function index(Request $request): Response
    {
        $request->validate(['search' => ['nullable', 'string']]);
        $perimeter = $this->sessions->optionalPerimeter($request);
        $search = $request->string('search')->trim()->substr(0, 200)->toString();
        $tree = $perimeter === null ? ['nodes' => [], 'total' => 0, 'pagination' => ['previous' => null, 'next' => null]] : $this->tree->tree($perimeter, $search);

        return Inertia::render('brain/explorer', [
            'nodes' => $tree['nodes'],
            'total' => $tree['total'],
            'pagination' => $tree['pagination'],
            'search' => $search,
            ...$this->sourceProps($request, $perimeter),
            'item' => null,
            'neighbourhood' => null,
            'hasPerimeter' => $perimeter !== null,
            'canPropose' => $perimeter !== null && $perimeter->role !== RoleEnum::Guest,
        ]);
    }

    /**
     * One item by id, stable key or path; 404 outside the perimeter.
     */
    public function show(Request $request, string $item): Response
    {
        $request->validate(['search' => ['nullable', 'string']]);
        $perimeter = $this->sessions->requirePerimeter($request);

        Gate::authorize('viewAny', Item::class);

        $itemModel = $this->reading->find($perimeter, $item);
        abort_if($itemModel === null, 404);
        Gate::authorize('view', $itemModel);
        $search = $request->string('search')->trim()->substr(0, 200)->toString();
        $tree = $this->tree->tree($perimeter, $search);
        $neighbourhood = $this->graph->neighbours($perimeter, $itemModel);
        $areas = array_values(array_unique([...$tree['areas'], $itemModel->area, ...array_column($neighbourhood['neighbours'], 'area')]));
        sort($areas);

        return Inertia::render('brain/explorer', [
            'nodes' => $tree['nodes'],
            'total' => $tree['total'],
            'pagination' => $tree['pagination'],
            'search' => $search,
            ...$this->sourceProps($request, $perimeter),
            'item' => $this->reading->item($perimeter, $itemModel),
            'areaNames' => (object) $this->areaNames->names($perimeter, $areas),
            'neighbourhood' => [
                'areas' => $areas,
                ...$neighbourhood,
            ],
            'hasPerimeter' => true,
            'canPropose' => $perimeter->role !== RoleEnum::Guest,
        ]);
    }

    /** @return array<string, \Closure> */
    private function sourceProps(Request $request, ?PerimeterData $perimeter): array
    {
        return [
            'hasSources' => fn (): bool => $this->sources->hasSources($perimeter),
            'sourceCreation' => fn (): ?array => $this->sources->creationOptions($perimeter),
            'firstSync' => fn (): ?array => $this->sources->firstSync(
                $perimeter,
                $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY),
            ),
        ];
    }
}
