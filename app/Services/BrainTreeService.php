<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;

/**
 * The explorer's file tree (#253): the brain items in the session perimeter as their
 * repositories lay them out, repository › folders › files, folders before files and both by
 * name. Each page contains at most one page of matching files.
 */
final class BrainTreeService
{
    /**
     * @return array{nodes: list<array<string, mixed>>, total: int, areas: list<string>, pagination: array{previous: ?string, next: ?string}}
     */
    public function tree(PerimeterData $perimeter, string $search = ''): array
    {
        $visibleItems = Item::query()->withinPerimeter($perimeter);
        $areas = (clone $visibleItems)->distinct()->orderBy('area')->pluck('area')->filter(static fn (mixed $area): bool => is_string($area))->values()->all();

        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $visibleItems->where(fn ($query) => $query->whereLike('items.title', $pattern)->orWhereLike('items.path', $pattern));
        }

        $files = $visibleItems
            ->leftJoin('sources', 'sources.id', '=', 'items.source_id')
            ->orderBy('items.path')
            ->orderBy('items.id')
            ->paginate(100, ['items.id', 'items.source_id', 'items.title', 'items.path', 'items.stable_key', 'items.status', 'items.type', 'sources.name as source_name'])
            ->withQueryString();

        /** @var array<string, array<string, mixed>> $roots */
        $roots = [];
        foreach ($files as $item) {
            $sourceName = (string) ($item->getAttribute('source_name') ?? $item->source_id);
            $roots[$item->source_id] ??= ['kind' => 'folder', 'name' => $sourceName, 'path' => $sourceName, 'children' => []];

            $segments = explode('/', $item->path);
            $fileName = array_pop($segments);
            $folder = &$roots[$item->source_id];
            $folderPath = $sourceName;

            foreach ($segments as $segment) {
                $folderPath .= '/'.$segment;
                $folder['children'][$segment] ??= ['kind' => 'folder', 'name' => $segment, 'path' => $folderPath, 'children' => []];
                $folder = &$folder['children'][$segment];
            }

            $folder['children']["\0".$fileName] = [
                'kind' => 'file',
                'id' => $item->id,
                'name' => $item->title !== '' ? $item->title : $fileName,
                'path' => $item->path,
                'stable_key' => $item->stable_key,
                'status' => $item->status->value,
                'type' => $item->type,
            ];
            unset($folder);
        }

        return [
            'nodes' => array_map($this->sorted(...), array_values($roots)),
            'total' => $files->total(),
            'pagination' => ['previous' => $files->previousPageUrl(), 'next' => $files->nextPageUrl()],
            'areas' => array_values($areas),
        ];
    }

    /**
     * Folders first, then files, each by name; children become a list.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function sorted(array $node): array
    {
        if ($node['kind'] !== 'folder') {
            return $node;
        }

        /** @var array<string, array<string, mixed>> $children */
        $children = $node['children'];
        $children = array_map($this->sorted(...), array_values($children));

        usort($children, static fn (array $left, array $right): int => [$left['kind'] === 'file', mb_strtolower((string) $left['name'])]
            <=> [$right['kind'] === 'file', mb_strtolower((string) $right['name'])]);

        $node['children'] = $children;

        return $node;
    }
}
