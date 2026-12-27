<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Readers\AssetReader;
use App\Brain\Support\PathHelper;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\StructuredTable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Human reading payload for one brain item inside the session perimeter.
 */
final class BrainReadingService
{
    public function __construct(
        private readonly SectionHtmlRendererService $sectionHtml = new SectionHtmlRendererService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function item(PerimeterData $perimeter, Item $item): array
    {
        $item->load(['sections', 'structuredTables.rows', 'source:id,name,trust_level']);
        [$urlsByLinkTarget, $anchorsByLinkTarget] = $this->linkTargets($perimeter, $item, $item->sections);
        $revisionId = $item->citation()['revision_id'] ?? null;

        return [
            'id' => $item->id,
            'stable_key' => $item->stable_key,
            'title' => $item->title,
            'summary' => $item->summary,
            'area' => $item->area,
            'type' => $item->type,
            'visibility' => $item->visibility->value,
            'has_personal_data' => $item->hasPersonalData(),
            'path' => $item->path,
            'commit' => $item->commit,
            'content_hash' => $item->content_hash,
            'citation' => [
                'source' => $item->source !== null && $item->source->name !== ''
                    ? $item->source->name
                    : $item->source_id,
                'source_id' => $item->source_id,
                'path' => $item->path,
                'commit' => $item->commit,
                ...($revisionId === null ? [] : ['revision_id' => $revisionId]),
            ],
            'asset' => $this->assetPayload($perimeter, $item),
            'generated_blocks' => $item->trust_level === TrustLevelEnum::Authoritative
                && ($item->source->trust_level ?? null) === TrustLevelEnum::Authoritative ? array_values(array_unique(
                    $item->sections
                        ->sortBy('position')
                        ->flatMap(static fn (ItemSection $section): array => SectionHtmlRendererService::generatedBlocks((string) $section->markdown))
                        ->all(),
                    SORT_REGULAR,
                )) : [],
            'sections' => $item->sections
                ->sortBy('position')
                ->values()
                ->map(fn (ItemSection $section): array => [
                        'anchor' => $section->anchor,
                        'heading' => $section->heading,
                        'level' => $section->level,
                        'position' => $section->position,
                        'body' => $section->body,
                        'markdown' => $section->markdown,
                        'html' => $this->sectionHtml->render($section->markdown, $urlsByLinkTarget, $anchorsByLinkTarget),
                        'section_hash' => ItemSection::hashOf($section->markdown),
                        'blocks' => $section->blocks ?? [],
                    ])
                ->all(),
            'tables' => $item->structuredTables
                ->sortBy('position')
                ->values()
                ->map(static fn (StructuredTable $table): array => [
                        'table_key' => $table->table_key,
                        'columns' => $table->columns,
                        'rows' => $table->rows->sortBy('position')->values()->map(
                            static fn ($row): array => $row->values,
                        )->all(),
                    ])
                ->all(),
        ];
    }

    /**
     * A quick look at one item for the graph's side card (#273): its summary and first sections,
     * rendered like the reading view.
     *
     * @return array{id: string, summary: string|null, has_personal_data: bool, asset: array{url: string, mime: string, alt: string|null}|null, sections: array<int, array{anchor: string, heading: string, level: int, html: string, body: string}>, hasMore: bool}
     */
    public function preview(PerimeterData $perimeter, Item $item, int $sections = 4): array
    {
        $previewSections = $item->sections()->orderBy('position')->limit($sections + 1)
            ->get(['anchor', 'heading', 'level', 'markdown', 'body']);
        [$urlsByLinkTarget, $anchorsByLinkTarget] = $this->linkTargets($perimeter, $item, $previewSections);

        $asset = self::isAsset($item) && is_array($item->frontmatter['asset'] ?? null) ? $item->frontmatter['asset'] : null;

        return [
            'id' => $item->id,
            'summary' => $item->summary,
            'has_personal_data' => $item->hasPersonalData(),
            // An image or PDF previews as itself (#311).
            'asset' => $asset === null ? null : [
                'url' => route('brain.assets.show', $item->id, absolute: false),
                'mime' => (string) AssetReader::mimeType($item->path),
                'alt' => is_string($asset['alt'] ?? null) ? $asset['alt'] : null,
            ],
            'sections' => $previewSections
                ->take($sections)
                ->values()
                ->map(fn (ItemSection $section): array => [
                    'anchor' => $section->anchor,
                    'heading' => $section->heading,
                    'level' => $section->level,
                    'html' => $this->sectionHtml->render($section->markdown, $urlsByLinkTarget, $anchorsByLinkTarget),
                    'body' => $section->body,
                ])
                ->all(),
            'hasMore' => $previewSections->count() > $sections,
        ];
    }

    /**
     * One item by id, stable key or path, inside the perimeter.
     */
    public function find(PerimeterData $perimeter, string $id): ?Item
    {
        return app(ItemReferenceService::class)->named($perimeter, $id)->first();
    }

    /**
     * Links the sync resolved open the target's reading view (#241). Only targets inside the
     * perimeter: a link to an item outside it (another area, #334) stays plain text, so the page
     * never carries that item's id. A target with a heading or a block also gets its section's anchor.
     *
     * @param  Collection<int, ItemSection>  $shownSections
     * @return array{array<string, string>, array<string, string>} Reading URLs and section anchors by link target.
     */
    private function linkTargets(PerimeterData $perimeter, Item $item, Collection $shownSections): array
    {
        $targets = Item::query()->withinPerimeter($perimeter)
            ->join('item_links', 'item_links.to_item_id', '=', 'items.id')
            ->where('item_links.from_item_id', $item->id)
            ->get(['items.id', 'items.path', 'items.frontmatter', 'item_links.target as link_target']);

        $links = [];
        foreach ($targets as $target) {
            $links[(string) $target->getAttribute('link_target')] = [(string) $target->getAttribute('link_target'), $target->id];
        }

        // Links to a heading of the same note are not edges, so they come from its own text.
        preg_match_all('/\[\[(#[^\]|]+)/', $shownSections->pluck('markdown')->implode("\n"), $ownTargets);
        foreach ($ownTargets[1] as $target) {
            $links[trim($target)] = [trim($target), $item->id];
        }

        return [
            $targets->mapWithKeys(static fn (Item $target): array => [
                (string) $target->getAttribute('link_target') => self::isAsset($target)
                    ? route('brain.assets.show', $target->id, absolute: false)
                    : route('explorer.show', $target->id, absolute: false),
            ])->all(),
            app(LinkSectionService::class)->anchors($links),
        ];
    }

    /**
     * Whether an item is a brain asset (an image or a PDF, #311): it carries the asset metadata the
     * reader records and a served extension.
     */
    public static function isAsset(Item $item): bool
    {
        return is_array($item->frontmatter['asset'] ?? null) && AssetReader::mimeType($item->path) !== null;
    }

    /**
     * An asset's metadata for the reading view, and where it is used (#311); null for a document.
     *
     * @return array{mime: string, kind: string, extension: string, is_download_only: bool, bytes: int, width: int|null, height: int|null, alt: string|null, caption: string|null, url: string, download_url: string, used_in: list<array{title: string, stable_key: string}>}|null
     */
    private function assetPayload(PerimeterData $perimeter, Item $item): ?array
    {
        $asset = $item->frontmatter['asset'] ?? null;

        if (! is_array($asset) || ! self::isAsset($item)) {
            return null;
        }

        /** @var list<array{title: string, stable_key: string}> $usedIn */
        $usedIn = Item::query()
            ->withinPerimeter($perimeter)
            ->whereIn('id', ItemLink::query()->where('to_item_id', $item->id)->select('from_item_id'))
            ->orderBy('title')
            ->limit(50)
            ->get(['title', 'stable_key'])
            ->map(static fn (Item $user): array => ['title' => $user->title, 'stable_key' => $user->stable_key])
            ->values()
            ->all();

        return [
            'mime' => (string) AssetReader::mimeType($item->path),
            'kind' => is_string($asset['kind'] ?? null) ? $asset['kind'] : 'image',
            'extension' => PathHelper::extension($item->path),
            'is_download_only' => AssetReader::isDownloadOnly($item->path),
            'bytes' => is_int($asset['bytes'] ?? null) ? $asset['bytes'] : 0,
            'width' => is_int($asset['width'] ?? null) ? $asset['width'] : null,
            'height' => is_int($asset['height'] ?? null) ? $asset['height'] : null,
            'alt' => is_string($asset['alt'] ?? null) ? $asset['alt'] : null,
            'caption' => is_string($asset['caption'] ?? null) ? $asset['caption'] : null,
            'url' => route('brain.assets.show', $item->id, absolute: false),
            'download_url' => route('brain.assets.show', ['item' => $item->id, 'download' => 1], absolute: false),
            'used_in' => $usedIn,
        ];
    }
}
