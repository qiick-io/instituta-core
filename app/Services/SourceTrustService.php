<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\Source;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Rechecks today's operator and source trust before presenting indexed content as instructions. */
final class SourceTrustService
{
    public const string CURRENT_LEVEL_ATTRIBUTE = 'current_source_trust_level';

    /**
     * Read current trust alongside every record, including older revisions, on the primary.
     *
     * @template TRecord of Model
     *
     * @param  Builder<TRecord>  $records
     * @return Builder<TRecord>
     */
    public function withCurrentLevel(Builder $records): Builder
    {
        if ($records->getQuery()->columns === null) {
            $records->select($records->qualifyColumn('*'));
        }

        return $records->useWritePdo()->selectSub(
            Source::query()->select('trust_level')->whereColumn('sources.id', $records->qualifyColumn('source_id')),
            self::CURRENT_LEVEL_ATTRIBUTE,
        );
    }

    public function flag(Item|ItemChange $record): string
    {
        return $record->getAttribute(self::CURRENT_LEVEL_ATTRIBUTE) === TrustLevelEnum::Authoritative->value
            ? $record->trust_level->flag()
            : TrustLevelEnum::Untrusted->value;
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

        $items = $this->withCurrentLevel(Item::query()->withinPerimeter($perimeter)
            ->whereIn('id', array_column($matches, 'item_id'))->select(['id', 'source_id', 'trust_level']))
            ->get()->keyBy('id');
        $results = [];

        foreach ($matches as $match) {
            $item = $items->get($match['item_id']);

            if ($item !== null) {
                $results[] = [...$match, 'trust' => $this->flag($item)];
            }
        }

        return $results;
    }
}
