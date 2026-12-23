<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The explorer's file tree (#253): repository folders first, then the children of an expanded
 * folder. The first paint lists sources only; each expansion reads one keyset page ordered by
 * path so a large brain never ships the whole visible collection.
 */
final class BrainTreeService
{
    /** Children returned for one folder expansion. */
    public const int CHILDREN_PAGE_SIZE = 100;

    /** Rows read from one folder while collapsing paths into unique children. */
    private const int SCAN_BATCH_SIZE = 200;

    /** Upper bound on rows examined for one children page, so a huge folder cannot scan the brain. */
    private const int SCAN_ROW_BUDGET = 5000;

    public function __construct(
        private readonly BrainPerimeterQueryService $perimeterQueries,
    ) {}

    /**
     * Source roots of the perimeter, without nested children.
     *
     * @return array{nodes: list<array<string, mixed>>, total: int}
     */
    public function tree(PerimeterData $perimeter): array
    {
        $nodes = [];

        foreach ($this->visibleSources($perimeter)->get() as $source) {
            $hasItems = Item::query()
                ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
                ->where('source_id', $source->id)
                ->exists();

            if (! $hasItems) {
                continue;
            }

            $nodes[] = [
                'kind' => 'folder',
                'name' => $source->name,
                'path' => $source->name,
                'source_id' => $source->id,
                'folder' => '',
                'has_children' => true,
                'children' => [],
            ];
        }

        return [
            'nodes' => $nodes,
            'total' => Item::query()->withinPerimeter($perimeter, shouldUseRecordLookup: true)->count(),
        ];
    }

    /**
     * One keyset page of a folder's children, ordered by item path.
     *
     * @return array{children: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function children(PerimeterData $perimeter, string $sourceId, string $folder, ?string $cursor): array
    {
        $source = $this->visibleSources($perimeter)->whereKey($sourceId)->first();

        if (! $source instanceof Source) {
            return ['children' => [], 'next_cursor' => null];
        }

        $children = [];
        $seen = $this->seenFromCursor($cursor, $folder);
        [$afterPath, $afterId] = $this->decodeCursor($cursor);
        $examined = 0;
        $hasMore = false;

        while (count($children) < self::CHILDREN_PAGE_SIZE && $examined < self::SCAN_ROW_BUDGET) {
            $batch = $this->folderItems($perimeter, $sourceId, $folder, $afterPath, $afterId)
                ->limit(self::SCAN_BATCH_SIZE)
                ->get(['id', 'source_id', 'title', 'path', 'stable_key', 'status', 'type']);

            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $item) {
                $examined++;
                $afterPath = $item->path;
                $afterId = $item->id;
                $child = $this->childFromPath($item, $source->name, $folder);

                if ($child === null) {
                    continue;
                }

                $childKey = $child['kind'] === 'file' ? 'file:'.$child['path'] : 'folder:'.$child['name'];

                if (isset($seen[$childKey])) {
                    continue;
                }

                $seen[$childKey] = true;
                $children[] = $child;

                if (count($children) === self::CHILDREN_PAGE_SIZE) {
                    $hasMore = $this->folderItems($perimeter, $sourceId, $folder, $afterPath, $afterId)->limit(1)->exists();
                    break 2;
                }

                if ($examined >= self::SCAN_ROW_BUDGET) {
                    $hasMore = true;
                    break 2;
                }
            }

            if ($batch->count() < self::SCAN_BATCH_SIZE) {
                break;
            }
        }

        return [
            'children' => $children,
            'next_cursor' => $hasMore && $afterPath !== null && $afterId !== null
                ? $this->encodeCursor($afterPath, $afterId)
                : null,
        ];
    }

    /**
     * Files whose title or path match the search, ordered by path.
     *
     * @return array{files: list<array<string, mixed>>, next_cursor: string|null, total: int}
     */
    public function search(PerimeterData $perimeter, string $search, ?string $cursor): array
    {
        $matching = Item::query()
            ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
            ->where(function (Builder $matchingItems) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $matchingItems->whereLike('title', $pattern)
                    ->orWhereLike('path', $pattern);
            });
        $total = (clone $matching)->count();
        $query = (clone $matching)->orderBy('path')->orderBy('id');
        [$afterPath, $afterId] = $this->decodeCursor($cursor);

        if ($afterPath !== null && $afterId !== null) {
            $query->where(function (Builder $after) use ($afterPath, $afterId): void {
                $after->where('path', '>', $afterPath)
                    ->orWhere(function (Builder $samePath) use ($afterPath, $afterId): void {
                        $samePath->where('path', $afterPath)->where('id', '>', $afterId);
                    });
            });
        }

        $items = $query->limit(self::CHILDREN_PAGE_SIZE + 1)
            ->get(['id', 'title', 'path', 'stable_key', 'status', 'type']);
        $hasMore = $items->count() > self::CHILDREN_PAGE_SIZE;
        $page = $items->take(self::CHILDREN_PAGE_SIZE);
        $last = $page->last();

        return [
            'files' => array_values($page->map(fn (Item $item): array => $this->fileNode($item))->all()),
            'next_cursor' => $hasMore && $last instanceof Item ? $this->encodeCursor($last->path, $last->id) : null,
            'total' => $total,
        ];
    }

    /**
     * Areas of items the perimeter can read, for the reading-view neighbourhood.
     *
     * @return list<string>
     */
    public function areas(PerimeterData $perimeter): array
    {
        return array_values(Item::query()
            ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
            ->orderBy('area')
            ->pluck('area')
            ->filter(static fn (mixed $area): bool => is_string($area) && $area !== '')
            ->unique()
            ->values()
            ->all());
    }

    /**
     * @return Builder<Source>
     */
    private function visibleSources(PerimeterData $perimeter): Builder
    {
        return $this->perimeterQueries->restrict(Source::query(), $perimeter)
            ->orderBy('name')
            ->orderBy('id');
    }

    /**
     * Items of one folder prefix, ordered by path for keyset paging.
     *
     * @return Builder<Item>
     */
    private function folderItems(
        PerimeterData $perimeter,
        string $sourceId,
        string $folder,
        ?string $afterPath,
        ?string $afterId,
    ): Builder {
        $query = Item::query()
            ->withinPerimeter($perimeter, shouldUseRecordLookup: true)
            ->where('source_id', $sourceId)
            ->orderBy('path')
            ->orderBy('id');

        if ($folder !== '') {
            Item::wherePathWithin($query, [$folder]);
        }

        if ($afterPath !== null && $afterId !== null) {
            $query->where(function (Builder $after) use ($afterPath, $afterId): void {
                $after->where('path', '>', $afterPath)
                    ->orWhere(function (Builder $samePath) use ($afterPath, $afterId): void {
                        $samePath->where('path', $afterPath)->where('id', '>', $afterId);
                    });
            });
        }

        return $query;
    }

    /**
     * The next path segment under `$folder`, as a folder or as the file itself.
     *
     * @return array<string, mixed>|null
     */
    private function childFromPath(Item $item, string $sourceName, string $folder): ?array
    {
        $prefix = $folder === '' ? '' : $folder.'/';

        if ($prefix !== '' && ! str_starts_with($item->path, $prefix)) {
            return null;
        }

        $rest = $prefix === '' ? $item->path : substr($item->path, strlen($prefix));

        if ($rest === '') {
            return null;
        }

        $slash = strpos($rest, '/');

        if ($slash === false) {
            return $this->fileNode($item);
        }

        $name = substr($rest, 0, $slash);
        $childFolder = $folder === '' ? $name : $folder.'/'.$name;

        return [
            'kind' => 'folder',
            'name' => $name,
            'path' => $sourceName.'/'.$childFolder,
            'source_id' => $item->source_id,
            'folder' => $childFolder,
            'has_children' => true,
            'children' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileNode(Item $item): array
    {
        $fileName = basename($item->path);

        return [
            'kind' => 'file',
            'id' => $item->id,
            'name' => $item->title !== '' ? $item->title : $fileName,
            'path' => $item->path,
            'stable_key' => $item->stable_key,
            'status' => $item->status->value,
            'type' => $item->type,
        ];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }

        $separator = strrpos($cursor, "\t");

        if ($separator === false) {
            return [$cursor, ''];
        }

        return [substr($cursor, 0, $separator), substr($cursor, $separator + 1)];
    }

    private function encodeCursor(string $path, string $id): string
    {
        return $path."\t".$id;
    }

    /**
     * Seed the collapsed-child set from the last scanned path so a folder already returned
     * on the previous page is not emitted again.
     *
     * @return array<string, true>
     */
    private function seenFromCursor(?string $cursor, string $folder): array
    {
        [$afterPath] = $this->decodeCursor($cursor);

        if ($afterPath === null) {
            return [];
        }

        $prefix = $folder === '' ? '' : $folder.'/';
        $rest = $prefix === '' ? $afterPath : (str_starts_with($afterPath, $prefix) ? substr($afterPath, strlen($prefix)) : '');

        if ($rest === '') {
            return [];
        }

        $slash = strpos($rest, '/');

        if ($slash === false) {
            return ['file:'.$afterPath => true];
        }

        return ['folder:'.substr($rest, 0, $slash) => true];
    }
}
