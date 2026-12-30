<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterViewsService;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Rechecks today's operator and source trust before presenting indexed content as instructions. */
final class SourceTrustService
{
    public const string CURRENT_LEVEL_ATTRIBUTE = 'current_source_trust_level';

    private const int READ_BATCH_SIZE = 100;

    /** @return array{maximum_trust_level: string, declared_trust_level: string|null, trust_level: string} */
    public function state(Source $source): array
    {
        return [
            'maximum_trust_level' => $source->maximum_trust_level->value,
            'declared_trust_level' => $source->declaredTrustLevel()?->value,
            'trust_level' => $source->trust_level->value,
        ];
    }

    /** Audit a ceiling decision in the write transaction, including automatic location resets. */
    public function recordCeilingChange(Source $source, TrustLevelEnum $previous, ?User $actor, ?string $policyRequestId = null): void
    {
        $event = activity('sources')->performedOn($source)->event('source.trust_changed')
            ->withProperties([
                'organisation_id' => $source->organisation_id,
                'trust_level' => $source->maximum_trust_level->value,
                'from' => $previous->value,
                'to' => $source->maximum_trust_level->value,
                ...($policyRequestId === null ? [] : ['policy_request_id' => $policyRequestId]),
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

        $records->useWritePdo()->selectSub(
            Source::query()->select('trust_level')->whereColumn('sources.id', $records->qualifyColumn('source_id')),
            self::CURRENT_LEVEL_ATTRIBUTE,
        );

        if ($records->getModel() instanceof Item) {
            $records->selectSub(ItemRevision::query()->select('id')->whereNotNull('items.native_text_hash')
                ->whereColumn('item_revisions.organisation_id', 'items.organisation_id')
                ->whereColumn('item_revisions.source_id', 'items.source_id')
                ->whereColumn('item_revisions.item_id', 'items.id')
                ->whereColumn('item_revisions.revision_generation', 'items.revision_generation')
                ->where('binding_generation', 0)->whereNull('withdrawn_at')->limit(1), 'revision_id');
        }

        return $records;
    }

    /**
     * MySQL authorizes and orders a narrow set of revision IDs once. The caller's
     * read transaction loads immutable revisions in batches, preserving precedence.
     * Mutable items continue to be authorized in the statement that loads them.
     *
     * @template TRecord of Model
     *
     * @param  Builder<covariant TRecord>  $records
     * @return Generator<int, TRecord>
     */
    public function iterateWithCurrentLevel(Builder $records): Generator
    {
        $model = $records->getModel();

        if (! $model instanceof ItemRevision || $model->getConnection()->getDriverName() !== 'mysql') {
            yield from $records->getQuery()->orders === null
                ? $records->lazyById(self::READ_BATCH_SIZE)
                : $records->lazy(self::READ_BATCH_SIZE);

            return;
        }

        $recordIds = (clone $records)->select($model->getQualifiedKeyName())->toBase()->cursor();
        $recordBodies = $this->withCurrentLevel($model->newQuery()->from(BrainPerimeterViewsService::sourceScopedTable($model->getTable())));
        $projection = $records->getQuery();

        // Keep computed search fields on the body lookup while the authorized cursor sorts only IDs.
        if ($projection->columns !== null) {
            $recordBodies->select($projection->columns)->getQuery()->setBindings($projection->getRawBindings()['select'], 'select');
        }

        foreach ($recordIds->chunk(self::READ_BATCH_SIZE) as $batch) {
            $ids = $batch->pluck($model->getKeyName())->all();
            $bodies = (clone $recordBodies)->whereKey($ids)->get()->keyBy($model->getKeyName());

            foreach ($ids as $id) {
                $body = $bodies->get($id);

                if ($body !== null) {
                    yield $body;
                }
            }
        }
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
