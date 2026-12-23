<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Data\GraphViewData;
use App\Http\Controllers\Controller;
use App\Services\BrainGraphService;
use App\Services\BrainSourcesService;
use App\Services\BrainTreeService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The whole brain as a graph (#254): nodes and links of the perimeter, laid out in the browser.
 * The view lives in the query string (#279), so a link reopens it as it was: `?focus=` (an item's
 * stable key) selects one node, `?to=` traces the path from it to another, `?area=` (comma list)
 * shows only those areas, `?layout=constellations` groups the nodes by area, `?review=` (proposals,
 * gaps) shows only items waiting for review and `?colour=freshness` colours by last change (#287).
 * The first payload is capped; further nodes load from `graph.expand`.
 */
final class GraphController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainGraphService $graph,
        private readonly BrainSourcesService $sources,
        private readonly BrainTreeService $tree,
    ) {}

    public function __invoke(Request $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $focus = $request->string('focus')->toString();
        $to = $request->string('to')->toString();
        $search = $request->string('search')->trim()->toString();
        $areas = $request->string('area')->explode(',')
            ->map(static fn (string $area): string => trim($area))
            ->filter(static fn (string $area): bool => $area !== '')
            ->unique()
            ->values()
            ->all();
        $areas = array_values($areas);
        $review = $request->string('review')->explode(',')
            ->map(static fn (string $signal): string => trim($signal))
            ->filter(static fn (string $signal): bool => in_array($signal, ['proposals', 'gaps'], true))
            ->unique()
            ->values()
            ->all();
        $review = array_values($review);
        $graphData = null;
        $readGraph = function () use ($perimeter, $focus, $to, $areas, $review, $search, &$graphData): array {
            return $graphData ??= $perimeter === null
                ? ['nodes' => [], 'edges' => [], 'node_total' => 0, 'node_cap' => BrainGraphService::NODE_CAP]
                : $this->graph->bounded($perimeter, new GraphViewData(
                    focus: $focus === '' ? null : $focus,
                    to: $to === '' ? null : $to,
                    areas: $areas,
                    review: $review,
                    search: $search,
                ));
        };

        return Inertia::render('brain/graph', [
            'firstSync' => fn (): ?array => $this->sources->firstSync(
                $perimeter,
                $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY),
            ),
            'nodes' => fn (): array => $readGraph()['nodes'],
            'edges' => fn (): array => $readGraph()['edges'],
            'nodeTotal' => fn (): int => $readGraph()['node_total'],
            'nodeCap' => fn (): int => $readGraph()['node_cap'],
            'filterAreas' => fn (): array => $perimeter === null ? [] : $this->tree->areas($perimeter),
            'hasPerimeter' => $perimeter !== null,
            'hasSources' => $this->sources->hasSources($perimeter),
            'sourceCreation' => fn (): ?array => $this->sources->creationOptions($perimeter),
            'focus' => $focus === '' ? null : $focus,
            'view' => [
                'areas' => $areas,
                'layout' => $request->string('layout')->toString() === 'constellations' ? 'constellations' : 'free',
                'to' => $to === '' ? null : $to,
                'review' => $review,
                'colour' => $request->string('colour')->toString() === 'freshness' ? 'freshness' : 'area',
            ],
        ]);
    }
}
