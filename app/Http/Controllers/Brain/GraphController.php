<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Services\BrainAreaService;
use App\Services\BrainGraphService;
use App\Services\BrainSourcesService;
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
 */
final class GraphController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainGraphService $graph,
        private readonly BrainSourcesService $sources,
        private readonly BrainAreaService $areaNames,
    ) {}

    public function __invoke(Request $request): Response
    {
        $request->validate(array_fill_keys(['focus', 'to', 'area', 'layout', 'review', 'colour'], ['nullable', 'string']));
        $perimeter = $this->sessions->optionalPerimeter($request);
        $focus = $request->string('focus')->toString();
        $to = $request->string('to')->toString();
        $areas = $request->string('area')->explode(',')
            ->map(static fn (string $area): string => trim($area))
            ->filter(static fn (string $area): bool => $area !== '')
            ->unique()
            ->values()
            ->all();
        $graphData = null;
        $readGraph = function () use ($perimeter, &$graphData): array {
            return $graphData ??= $perimeter === null ? ['nodes' => [], 'edges' => []] : $this->graph->whole($perimeter);
        };

        return Inertia::render('brain/graph', [
            'firstSync' => fn (): ?array => $this->sources->firstSync(
                $perimeter,
                $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY),
            ),
            'nodes' => fn (): array => $readGraph()['nodes'],
            'edges' => fn (): array => $readGraph()['edges'],
            'areaNames' => fn (): object => (object) ($perimeter === null ? []
                : $this->areaNames->names($perimeter, array_values(array_unique(array_column($readGraph()['nodes'], 'area'))))),
            'hasPerimeter' => $perimeter !== null,
            'hasSources' => $this->sources->hasSources($perimeter),
            'sourceCreation' => fn (): ?array => $this->sources->creationOptions($perimeter),
            'focus' => $focus === '' ? null : $focus,
            'view' => [
                'areas' => $areas,
                'layout' => $request->string('layout')->toString() === 'constellations' ? 'constellations' : 'free',
                'to' => $to === '' ? null : $to,
                'review' => $request->string('review')->explode(',')
                    ->map(static fn (string $signal): string => trim($signal))
                    ->filter(static fn (string $signal): bool => in_array($signal, ['proposals', 'gaps'], true))
                    ->unique()
                    ->values()
                    ->all(),
                'colour' => $request->string('colour')->toString() === 'freshness' ? 'freshness' : 'area',
            ],
        ]);
    }
}
