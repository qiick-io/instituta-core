<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Brain\Data\PerimeterData;
use App\Http\Requests\BrainStatsRequest;
use App\Services\AgentLessonMetricsService;
use App\Services\BrainAreaService;
use App\Services\BrainResponseMetricsService;
use App\Services\Dashboard\BrainActivityMetricsService;
use App\Services\Dashboard\BrainReviewMetricsService;
use App\Services\Dashboard\BrainUsageMetricsService;
use App\Services\SessionPerimeterService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Value and Activity tabs of the dashboard: is the brain used, does it answer, and which parts
 * are active. Gated by the perimeter like the Overview. Watching these pages is never counted as use.
 */
final class BrainValueController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainUsageMetricsService $usage,
        private readonly BrainActivityMetricsService $activity,
        private readonly BrainReviewMetricsService $reviews,
        private readonly BrainAreaService $areaNames,
        private readonly AgentLessonMetricsService $lessonMetrics,
        private readonly BrainResponseMetricsService $responseMetrics,
    ) {}

    public function value(BrainStatsRequest $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        if ($perimeter === null) {
            return Inertia::render('dashboard/value', ['hasPerimeter' => false]);
        }

        $period = $request->period();
        $productId = $request->productId();

        return Inertia::render('dashboard/value', [
            ...$this->filters($request, $perimeter),
            'usage' => Inertia::defer(fn (): ?array => $this->usage->usage($perimeter, $period, $productId), 'usage'),
            'agentResponses' => Inertia::defer(fn (): ?array => $this->responseMetrics->metrics($perimeter, $period, $productId), 'agent-responses'),
            'gaps' => Inertia::defer(fn (): ?array => $this->reviews->gaps($perimeter, $period, $productId), 'reviews'),
            'reviews' => Inertia::defer(fn (): ?array => $this->reviews->reviews($perimeter, $period, $productId), 'reviews'),
            'lessons' => Inertia::defer(fn (): array => $this->reviews->lessons($perimeter, $period, $productId), 'reviews'),
            'lessonImpact' => Inertia::defer(fn (): array => $this->lessonMetrics->metrics($perimeter, $request->user(), $period, $productId, includeOutcomes: true), 'reviews'),
        ]);
    }

    public function activity(BrainStatsRequest $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        if ($perimeter === null) {
            return Inertia::render('dashboard/activity', ['hasPerimeter' => false]);
        }

        $period = $request->period();
        $productId = $request->productId();
        $measure = $request->measure();

        // One deferred group shares one authorised read. It lives in this request only, never in a service.
        $items = null;
        $visibleItems = function () use (&$items, $perimeter): array {
            return $items ??= $this->activity->visibleItems($perimeter);
        };

        return Inertia::render('dashboard/activity', [
            ...$this->filters($request, $perimeter),
            'measure' => $measure->value,
            'activity' => Inertia::defer(fn (): array => $this->activity->activity($perimeter, $visibleItems(), $period, $productId, $measure), 'activity'),
            'areaNames' => Inertia::defer(fn (): object => (object) $this->areaNames->names($perimeter, array_values(array_unique(array_column($visibleItems(), 'area')))), 'activity'),
            'unused' => Inertia::defer(fn (): array => $this->activity->unused($perimeter, $visibleItems(), $productId), 'activity'),
        ]);
    }

    /** @return array{hasPerimeter: true, period: int, product: string|null, products: list<array{id: string, name: string}>} */
    private function filters(BrainStatsRequest $request, PerimeterData $perimeter): array
    {
        $products = $this->usage->products($perimeter);
        $productId = $request->productId();
        // An unknown and an invisible product give the same answer.
        abort_unless($productId === null || in_array($productId, array_column($products, 'id'), true), 404);

        return ['hasPerimeter' => true, 'period' => $request->period()->length, 'product' => $productId, 'products' => $products];
    }
}
