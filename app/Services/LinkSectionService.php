<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Support\ObsidianSyntaxParser;
use App\Models\Item;
use App\Models\ItemSection;
use Illuminate\Support\Collection;

/** Finds the section that a link names by heading or block. Callers pass only items the reader may see. */
final class LinkSectionService
{
    /**
     * Reads the target's current sections, so an edited heading needs no update of the notes that link to it.
     *
     * @param  array<string, array{string, string}>  $links  Target text and target item ID, under a key of the caller's choice.
     * @param  Collection<array-key, Item>|null  $items  Items with loaded sections, for a pinned read.
     * @return array<string, string> Section anchors under the same keys.
     */
    public function anchors(array $links, ?Collection $items = null): array
    {
        $links = array_filter($links, static fn (array $link): bool => str_contains($link[0], '#'));
        if ($links === []) {
            return [];
        }

        $itemIds = array_values(array_unique(array_column($links, 1)));
        $sections = $items !== null
            ? $items->only($itemIds)->flatMap(static fn (Item $item): array => $item->sections->map(
                static fn (ItemSection $section): ItemSection => $section->forceFill(['item_id' => $item->id]),
            )->all())
            : ItemSection::query()->whereIn('item_id', $itemIds)->get(['item_id', 'anchor', 'heading', 'level', 'position', 'markdown']);
        $sectionsByItem = $sections->sortBy('position')->groupBy('item_id')->map(static fn (Collection $group): array => array_values($group
            ->map(static fn (ItemSection $section): array => $section->only(['anchor', 'heading', 'level', 'markdown']))->all()));

        $anchors = [];
        foreach ($links as $key => [$target, $itemId]) {
            $anchor = ObsidianSyntaxParser::sectionAnchor($target, $sectionsByItem->get($itemId, []));
            if ($anchor !== null) {
                $anchors[$key] = $anchor;
            }
        }

        return $anchors;
    }
}
