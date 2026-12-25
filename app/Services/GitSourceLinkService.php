<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\ItemData;
use App\Brain\Support\IndexStringService;
use App\Brain\Support\ObsidianSyntaxParser;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Source;
use App\Models\VaultVersion;
use Illuminate\Support\Facades\DB;

/**
 * Updates graph edges whose origin or possible destination changed in a Git sync.
 *
 * @phpstan-type LinkLookup array{paths: array<string, string>, suffixes: array<string, string>, names: array<string, string>}
 */
final readonly class GitSourceLinkService
{
    /** Wiki targets cannot contain a pipe, so this prefix keeps aliases behind every title and file name. */
    private const string ALIAS_PREFIX = '|';

    /** Preserve the original lookup names even when a title is shortened or a stable key moves.
     * @return list<string>
     */
    public function keys(ItemData $item): array
    {
        $names = [$item->title, IndexStringService::fit($item->title), $item->stableKey, IndexStringService::fit($item->stableKey), basename($item->path, '.md'),
            ...array_map(static fn (string $alias): string => self::ALIAS_PREFIX.$alias, ObsidianSyntaxParser::names($item->frontmatter['aliases'] ?? null))];

        return array_values(array_unique(array_filter(
            array_map(static fn (string $name): string => mb_strtolower(trim($name)), $names),
            static fn (string $name): bool => $name !== '',
        )));
    }

    /**
     * Capture affected foreign keys before pruning can set them to null.
     *
     * @param  list<string>  $itemIds
     * @return array<string, string>
     */
    public function inboundTargets(array $itemIds): array
    {
        $targets = [];
        foreach (array_chunk($itemIds, SourceSyncChunkService::ITEM_LIMIT) as $ids) {
            foreach (DB::table('item_links')->useWritePdo()->whereIn('to_item_id', $ids)->pluck('to_item_id', 'id') as $id => $target) {
                $targets[$id] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param  list<string>  $changedItemIds
     * @param  array<string, string>  $inbound
     * @return list<string> Unchanged items that need a new vault revision for their updated links.
     */
    public function resolve(Source $source, VaultVersion $vault, array $changedItemIds, array $inbound): array
    {
        if ($changedItemIds === [] && $inbound === []) {
            return [];
        }

        $changed = array_fill_keys($changedItemIds, true);
        $items = Item::query()->useWritePdo()->where('source_id', $source->id)->get(['id', 'path', 'git_path', 'git_link_keys'])
            ->sort(static fn (Item $first, Item $second): int => strcmp($first->git_path ?? $first->path, $second->git_path ?? $second->path)
                ?: strcmp($first->id, $second->id));
        $paths = $affectedPaths = $names = $affectedNames = [];
        foreach ($items as $item) {
            $rawPath = $item->git_path !== null && IndexStringService::fitPath($item->git_path) === $item->path ? $item->git_path : $item->path;
            $paths[$rawPath] = $item->id;
            $paths[$item->path] = $item->id;
            if (isset($changed[$item->id])) {
                $affectedPaths[$rawPath] = $item->id;
                $affectedPaths[$item->path] = $item->id;
            }

            foreach ($item->git_link_keys ?? [] as $name) {
                $names[$name] ??= $item->id;
                if (isset($changed[$item->id])) {
                    $affectedNames[$name] ??= $item->id;
                }
            }
        }

        $aliases = $this->aliases($source);
        $lookup = $this->lookup($paths + $aliases, $names);
        $affected = $this->lookup($affectedPaths + array_filter($aliases, static fn (string $id): bool => isset($changed[$id])), $affectedNames);
        $originPaths = $items->mapWithKeys(static fn (Item $item): array => [$item->id => $item->git_path ?? $item->path])->all();

        $revised = [];
        $updates = [];
        foreach ($this->outboundLinks(array_keys($originPaths)) as $link) {
            $target = $link->raw_target ?? $link->target;
            $fromPath = $originPaths[$link->from_item_id];
            if (! isset($changed[$link->from_item_id]) && ! isset($inbound[$link->id])
                && $this->resolveTarget($fromPath, $target, $affected) === null) {
                continue;
            }

            $targetId = $this->resolveTarget($fromPath, $target, $lookup);
            if ($targetId !== $link->to_item_id) {
                $updates[] = [$link->id, $targetId];
            }

            if (! isset($changed[$link->from_item_id]) && $targetId !== ($inbound[$link->id] ?? $link->to_item_id)) {
                $revised[$link->from_item_id] = true;
            }
        }

        $chunks = app(SourceSyncChunkService::class);
        foreach (array_chunk($updates, SourceSyncChunkService::ITEM_LIMIT) as $position => $batch) {
            $chunks->run($source, $vault, 'Git link resolution', $position + 1, function () use ($batch): void {
                foreach ($batch as [$id, $targetId]) {
                    DB::table('item_links')->where('id', $id)->update(['to_item_id' => $targetId]);
                }
            });
        }

        return array_keys($revised);
    }

    /**
     * The source's item IDs bound each scan. A join sorted by link ID can allocate
     * a sort buffer for all of the source's links before MySQL applies the page limit.
     *
     * @param  list<string>  $itemIds
     * @return iterable<ItemLink>
     */
    private function outboundLinks(array $itemIds): iterable
    {
        foreach (array_chunk($itemIds, SourceSyncChunkService::ITEM_LIMIT) as $ids) {
            yield from ItemLink::query()->useWritePdo()->whereIn('from_item_id', $ids)
                ->select(['id', 'from_item_id', 'to_item_id', 'target', 'raw_target'])
                ->lazyById(SourceSyncChunkService::ITEM_LIMIT);
        }
    }

    /** @return array<string, string> */
    private function aliases(Source $source): array
    {
        $aliases = $sequences = [];
        $rows = DB::table('item_aliases as aliases')->useWritePdo()->join('items', 'items.id', '=', 'aliases.item_id')
            ->join('vault_versions', 'vault_versions.id', '=', 'aliases.vault_version_id')
            ->where('items.source_id', $source->id)
            ->select(['aliases.id', 'aliases.path', 'aliases.item_id', 'vault_versions.sequence'])
            ->lazyById(SourceSyncChunkService::ITEM_LIMIT, 'aliases.id', 'id');

        foreach ($rows as $row) {
            $sequence = $row->sequence ?? PHP_INT_MAX;
            if ($sequence >= ($sequences[$row->path] ?? 0)) {
                $aliases[$row->path] = $row->item_id;
                $sequences[$row->path] = $sequence;
            }
        }

        return $aliases;
    }

    /**
     * @param  array<string, string>  $paths
     * @param  array<string, string>  $names
     * @return LinkLookup
     */
    private function lookup(array $paths, array $names): array
    {
        $suffixes = [];
        foreach ($paths as $path => $id) {
            $path = (string) $path;
            if (str_ends_with($path, '.md')) {
                $suffixes[substr($path, 0, -3)] ??= $id;
            }

            while (($separator = strpos($path, '/')) !== false) {
                $path = substr($path, $separator + 1);
                $suffixes[$path] ??= $id;
            }
        }

        return ['paths' => $paths, 'suffixes' => $suffixes, 'names' => $names];
    }

    /** @param LinkLookup $lookup */
    private function resolveTarget(string $fromPath, string $target, array $lookup): ?string
    {
        $relative = self::pathRelativeTo($fromPath, $target);
        if ($relative !== null) {
            $itemId = $lookup['paths'][$relative] ?? $lookup['paths'][IndexStringService::fitPath($relative)] ?? null;
            if ($itemId !== null) {
                return $itemId;
            }
        }

        $path = self::normalizedTarget($target);
        if ($path === '') {
            return null;
        }

        $name = mb_strtolower(preg_replace('/\.md$/i', '', $path) ?? $path);

        return $lookup['paths'][$path]
            ?? $lookup['paths'][IndexStringService::fitPath($path)]
            ?? $lookup['suffixes'][$path]
            ?? self::named($name, $lookup['names']);
    }

    /**
     * Resolve a lower-cased name by title, stable key or file name, then by alias.
     *
     * @param  array<string, string>  $names
     */
    public static function named(string $name, array $names): ?string
    {
        return $names[$name] ?? $names[basename($name)] ?? $names[self::ALIAS_PREFIX.$name] ?? null;
    }

    /** Remove Markdown or wiki-link decoration before looking for a path or name. */
    public static function normalizedTarget(string $target): string
    {
        $normalized = trim($target);
        $normalized = preg_replace('/^\[\[|\]\]$/', '', $normalized) ?? $normalized;
        $normalized = trim(explode('|', explode('#', $normalized)[0])[0]);

        return rawurldecode(ltrim($normalized, './'));
    }

    /** Resolve a relative target against the linking file's folder. */
    public static function pathRelativeTo(string $fromPath, string $target): ?string
    {
        $target = rawurldecode(trim(explode('#', explode('?', $target)[0])[0]));

        if ($target === '' || str_starts_with($target, '/') || preg_match('#^[a-z][a-z\d+.-]*:#i', $target) === 1) {
            return null;
        }

        $parts = [];
        $folder = dirname($fromPath);

        foreach (explode('/', ($folder === '.' ? '' : $folder.'/').$target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return $parts === [] ? null : implode('/', $parts);
    }
}
