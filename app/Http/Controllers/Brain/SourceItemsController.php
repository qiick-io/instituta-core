<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Models\Item;
use App\Models\Source;
use App\Services\BrainSourcesService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Lists the readable files belonging to one visible source. */
final class SourceItemsController extends Controller
{
    public function __invoke(ListQueryRequest $request, Source $source, SessionPerimeterService $sessions, BrainSourcesService $sources): Response
    {
        $perimeter = $sessions->requirePerimeter($request);
        Gate::authorize('viewAny', Item::class);
        Gate::authorize('viewInPerimeter', [$source, $perimeter]);

        return Inertia::render('brain/sources/items', [
            'source' => ['id' => $source->id, 'name' => $source->name],
            'items' => $sources->items($source, $perimeter, $request->search(), $request->perPage()),
            'search' => $request->search(),
        ]);
    }
}
