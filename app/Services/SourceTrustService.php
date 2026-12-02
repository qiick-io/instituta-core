<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Models\Item;
use App\Models\Source;

/** Rechecks today's operator and source trust before presenting indexed content as instructions. */
final class SourceTrustService
{
    public function forItem(Item $item): string
    {
        return $this->flag($item->source_id, $item->trust_level);
    }

    public function flag(string $sourceId, TrustLevelEnum $indexedTrust): string
    {
        if ($indexedTrust !== TrustLevelEnum::Authoritative) {
            return $indexedTrust->flag();
        }

        $current = Source::query()->useWritePdo()->whereKey($sourceId)->value('trust_level');

        return $indexedTrust->cappedBy($current instanceof TrustLevelEnum ? $current : TrustLevelEnum::Untrusted)->flag();
    }

    /**
     * @param  list<array{section_id: string, item_id: string, anchor: string, heading: string, score: float}>  $matches
     * @return list<array{section_id: string, item_id: string, anchor: string, heading: string, score: float, trust: string}>
     */
    public function forSimilarityHits(PerimeterData $perimeter, array $matches): array
    {
        if ($matches === []) {
            return [];
        }

        $items = Item::query()->withinPerimeter($perimeter)->whereIn('id', array_column($matches, 'item_id'))
            ->get(['id', 'source_id', 'trust_level'])->keyBy('id');
        $results = [];

        foreach ($matches as $match) {
            $item = $items->get($match['item_id']);

            if ($item !== null) {
                $results[] = [...$match, 'trust' => $this->forItem($item)];
            }
        }

        return $results;
    }
}
