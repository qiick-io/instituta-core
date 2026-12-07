<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Rechecks today's operator and source trust before presenting indexed content as instructions. */
final class SourceTrustService
{
    public const string CURRENT_LEVEL_ATTRIBUTE = 'current_source_trust_level';

    /** @return array{maximum_trust_level: string, declared_trust_level: string|null, trust_level: string} */
    public function state(Source $source): array
    {
        return [
            'maximum_trust_level' => $source->maximum_trust_level->value,
            'declared_trust_level' => $source->declaredTrustLevel()?->value,
            'trust_level' => $source->trust_level->value,
        ];
    }

    /**
     * Read trust for repositories visible in this perimeter without returning locations.
     *
     * @return list<array{id: string, name: string, maximum_trust_level: string, declared_trust_level: string|null, trust_level: string}>
     */
    public function sources(PerimeterData $perimeter): array
    {
        $sources = app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'maximum_trust_level', 'last_sync_report', 'trust_level'])
            ->map(fn (Source $source): array => ['id' => $source->id, 'name' => $source->name, ...$this->state($source)])
            ->all();

        return array_values($sources);
    }

    /** Audit a ceiling decision in the write transaction, including automatic location resets. */
    public function recordCeilingChange(Source $source, TrustLevelEnum $previous, ?User $actor): void
    {
        $event = activity('sources')->performedOn($source)->event('source.trust_changed')
            ->withProperties([
                'organisation_id' => $source->organisation_id,
                'trust_level' => $source->maximum_trust_level->value,
                'from' => $previous->value,
                'to' => $source->maximum_trust_level->value,
            ]);

        ($actor === null ? $event->causedByAnonymous() : $event->causedBy($actor))->log('source.trust_changed');
    }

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
