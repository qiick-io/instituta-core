<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\ExplorerChildrenRequest;
use App\Http\Requests\Brain\ExplorerFilesRequest;
use App\Models\Item;
use App\Services\BrainGraphService;
use App\Services\BrainReadingService;
use App\Services\BrainSourcesService;
use App\Services\BrainTreeService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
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
    ) {}

    public function index(Request $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $search = $request->string('search')->trim()->substr(0, 200)->toString();
        $cursor = $request->string('cursor')->toString();
        $payload = $this->treePayload($perimeter, $search, $cursor === '' ? null : $cursor);

        return Inertia::render('brain/explorer', [
            ...$payload,
            'openFolders' => [],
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
        $perimeter = $this->sessions->requirePerimeter($request);

        Gate::authorize('viewAny', Item::class);

        $itemModel = $this->reading->find($perimeter, $item);
        abort_if($itemModel === null, 404);
        Gate::authorize('view', $itemModel);
        $search = $request->string('search')->trim()->substr(0, 200)->toString();
        $cursor = $request->string('cursor')->toString();

        return Inertia::render('brain/explorer', [
            ...$this->treePayload($perimeter, $search, $cursor === '' ? null : $cursor),
            'openFolders' => $this->openFolders($itemModel),
            'search' => $search,
            ...$this->sourceProps($request, $perimeter),
            'item' => $this->reading->item($perimeter, $itemModel),
            'neighbourhood' => [
                'areas' => $this->tree->areas($perimeter),
                'neighbours' => $this->graph->neighbours($perimeter, $itemModel),
            ],
            'hasPerimeter' => true,
            'canPropose' => $perimeter->role !== RoleEnum::Guest,
        ]);
    }

    public function children(ExplorerChildrenRequest $request): JsonResponse
    {
        $perimeter = $this->sessions->requirePerimeter($request);

        Gate::authorize('viewAny', Item::class);

        return response()->json($this->tree->children(
            $perimeter,
            $request->sourceId(),
            $request->folder(),
            $request->cursor(),
        ));
    }

    public function files(ExplorerFilesRequest $request): JsonResponse
    {
        $perimeter = $this->sessions->requirePerimeter($request);

        Gate::authorize('viewAny', Item::class);

        return response()->json($this->tree->search($perimeter, $request->search(), $request->cursor()));
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, total: int, nextCursor: string|null}
     */
    private function treePayload(?PerimeterData $perimeter, string $search, ?string $cursor): array
    {
        if ($perimeter === null) {
            return ['nodes' => [], 'total' => 0, 'nextCursor' => null];
        }

        if ($search !== '') {
            $files = $this->tree->search($perimeter, $search, $cursor);

            return [
                'nodes' => $files['files'],
                'total' => $files['total'],
                'nextCursor' => $files['next_cursor'],
            ];
        }

        $tree = $this->tree->tree($perimeter);

        return [
            'nodes' => $tree['nodes'],
            'total' => $tree['total'],
            'nextCursor' => null,
        ];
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

    /**
     * Folder keys the tree must expand so the open file is visible.
     *
     * @return list<array{source_id: string, folder: string}>
     */
    private function openFolders(Item $item): array
    {
        $folders = [['source_id' => $item->source_id, 'folder' => '']];
        $segments = explode('/', $item->path);
        array_pop($segments);
        $folder = '';

        foreach ($segments as $segment) {
            $folder = $folder === '' ? $segment : $folder.'/'.$segment;
            $folders[] = ['source_id' => $item->source_id, 'folder' => $folder];
        }

        return $folders;
    }
}
