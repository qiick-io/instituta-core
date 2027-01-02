<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Brain\Enums\ScopeTypeEnum;
use App\Data\GraphBatchData;
use App\Http\Controllers\Controller;
use App\Services\BrainAreaService;
use App\Services\BrainGraphService;
use App\Services\BrainSourcesService;
use App\Services\GraphRevisionService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The brain as a graph (#254): area counts or a bounded view, laid out in the browser.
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
        private readonly GraphRevisionService $revisions,
    ) {}

    public function __invoke(Request $request): Response
    {
        $request->validate([
            ...array_fill_keys(['focus', 'to', 'layout', 'colour'], ['nullable', 'string', 'max:4000']),
            'area' => ['nullable', 'string', 'max:4000'],
            'search' => ['nullable', 'string', 'max:200'],
            'review' => ['nullable', 'string', 'max:200'],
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
        $review = $request->string('review')->explode(',')
            ->map(static fn (string $signal): string => trim($signal))
            ->filter(static fn (string $signal): bool => in_array($signal, ['proposals', 'gaps'], true))
            ->unique()
            ->values()
            ->all();
        $hasFilter = $focus !== '' || $to !== '' || $areas !== [] || $search !== '' || $review !== [];
        $isOverview = ! $hasFilter && $perimeter?->scopeType !== ScopeTypeEnum::Product;
        $areaCounts = null;
        $readAreaCounts = function () use ($perimeter, &$areaCounts): array {
            return $areaCounts ??= $perimeter === null ? [] : $this->graph->countsByArea($perimeter);
        };

        return Inertia::render('brain/graph', [
            'firstSync' => fn (): ?array => $this->sources->firstSync(
                $perimeter,
                $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY),
            ),
            'batch' => fn (): GraphBatchData => match (true) {
                $perimeter === null, $isOverview => new GraphBatchData,
                ! $hasFilter => $this->graph->streamBatch($perimeter, null),
                default => $this->graph->focusedBatch($perimeter, $focus, $to, $areas, $search),
            },
            'isOverview' => $isOverview,
            'overviewEdges' => fn (): array => $isOverview && $perimeter !== null ? $this->graph->overviewEdges($perimeter) : [],
            'isWholeBrainBatch' => ! $isOverview && ! $hasFilter,
            'areaCounts' => fn (): object => (object) $readAreaCounts(),
            'areaNames' => fn (): object => (object) ($perimeter === null ? []
                : $this->areaNames->names($perimeter, array_keys($readAreaCounts()))),
            'collectionQuery' => ['search' => $search, 'areas' => $areas, 'focus' => $focus, 'review' => $review],
            'scopeId' => $perimeter?->scopeId,
            'revision' => fn (): ?string => $perimeter === null ? null
                : $this->revisions->revision($perimeter, array_sum($readAreaCounts())),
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
