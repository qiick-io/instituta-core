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
 * The brain as a paged graph (#254): visible nodes and links, laid out in the browser.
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
        $request->validate([
            ...array_fill_keys(['focus', 'to', 'layout', 'review', 'colour'], ['nullable', 'string']),
            'area' => ['nullable', 'string', 'max:4000'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);
        $perimeter = $this->sessions->optionalPerimeter($request);
        $focus = $request->string('focus')->toString();
        $to = $request->string('to')->toString();
        $search = $request->string('search')->trim()->toString();
        $areas = array_values($request->string('area')->explode(',')
            ->map(static fn (string $area): string => trim($area))
            ->filter(static fn (string $area): bool => $area !== '')
            ->unique()
            ->all());
        $graphData = null;
        $readGraph = function () use ($perimeter, $focus, $to, $areas, $search, &$graphData): array {
            return $graphData ??= $perimeter === null
                ? ['nodes' => [], 'edges' => [], 'pagination' => ['previous' => null, 'next' => null], 'hasTruncatedNodes' => false, 'hasTruncatedEdges' => false]
                : $this->graph->page($perimeter, $focus, $to, $areas, $search);
        };
        $availableAreas = null;
        $readAreas = function () use ($perimeter, &$availableAreas): array {
            return $availableAreas ??= $perimeter === null ? [] : $this->graph->areas($perimeter);
        };

        return Inertia::render('brain/graph', [
            'firstSync' => fn (): ?array => $this->sources->firstSync(
                $perimeter,
                $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY),
            ),
            'nodes' => fn (): array => $readGraph()['nodes'],
            'edges' => fn (): array => $readGraph()['edges'],
            'pagination' => fn (): array => $readGraph()['pagination'],
            'hasTruncatedNodes' => fn (): bool => $readGraph()['hasTruncatedNodes'],
            'hasTruncatedEdges' => fn (): bool => $readGraph()['hasTruncatedEdges'],
            'availableAreas' => $readAreas,
            'areaNames' => fn (): object => (object) ($perimeter === null ? []
                : $this->areaNames->names($perimeter, array_values(array_unique([...$readAreas(), ...array_column($readGraph()['nodes'], 'area')])))),
            'collectionQuery' => ['search' => $search, 'areas' => $areas, 'focus' => $focus],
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
