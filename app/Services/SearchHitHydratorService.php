<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use App\Models\ItemSection;

/**
 * Turns raw section matches from a search driver into contract hits (#216): one hit per matching
 * section, with its anchor and heading, so an agent can open it with `get_section` directly. At
 * most {@see self::MAX_SECTIONS_PER_ITEM} sections per item, so one long item does not fill the
 * list. Shared by the keyword and semantic search implementations.
 */
final class SearchHitHydratorService
{
    public const int MAX_SECTIONS_PER_ITEM = 2;

    /**
     * @param  list<array{section_id: string, item_id: string, snippet: string, score: float}>  $matches  best first
     * @return list<array{
     *     id: string,
     *     title: string,
     *     summary: string,
     *     status: string,
     *     superseded_by: string|null,
     *     anchor: string|null,
     *     heading: string|null,
     *     token_estimate: int,
     *     snippet: string,
     *     trust: string,
     *     score: float,
     *     citation: array{source: string, path: string, section: string|null, commit: string|null, uri: string, revision_id?: string}
     * }>
     */
    public function hydrate(PerimeterData $perimeter, array $matches, int $limit): array
    {
        $kept = [];
        $sectionsPerItem = [];

        foreach ($matches as $match) {
            $count = $sectionsPerItem[$match['item_id']] ?? 0;
            if ($count >= self::MAX_SECTIONS_PER_ITEM) {
                continue;
            }

            $sectionsPerItem[$match['item_id']] = $count + 1;
            $kept[] = $match;

            if (count($kept) >= $limit) {
                break;
            }
        }

        if ($kept === []) {
            return [];
        }

        $trust = app(SourceTrustService::class);
        $items = $trust->withCurrentLevel(Item::query()->withinPerimeter($perimeter)
            ->whereIn('id', array_column($kept, 'item_id'))
            ->select(['id', 'source_id', 'stable_key', 'title', 'summary', 'status', 'superseded_by', 'path', 'commit', 'trust_level']))
            ->get()->keyBy('id');
        $sections = ItemSection::query()->useWritePdo()->whereIn('item_id', $items->modelKeys())
            ->whereIn('id', array_column($kept, 'section_id'))
            ->get(['id', 'item_id', 'anchor', 'heading', 'token_estimate'])
            ->keyBy('id');

        $hits = [];
        foreach ($kept as $match) {
            /** @var Item|null $item */
            $item = $items->get($match['item_id']);
            if ($item === null) {
                continue;
            }

            /** @var ItemSection|null $section */
            $section = $sections->get($match['section_id']);

            if ($section === null || $section->item_id !== $item->id) {
                continue;
            }

            $hits[] = [
                'id' => $item->id,
                'title' => $item->title,
                'summary' => $item->summary ?? '',
                'status' => $item->status->value,
                'superseded_by' => $item->superseded_by,
                'anchor' => $section->anchor,
                'heading' => $section->heading,
                'token_estimate' => $section->token_estimate,
                'snippet' => $match['snippet'],
                'trust' => $trust->flag($item),
                'score' => round($match['score'], 6),
                'citation' => $item->citation($section->anchor),
            ];
        }

        return $hits;
    }
}
