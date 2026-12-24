<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Evidence pins require access to both the exact revision and its current item. */
final readonly class AgentLessonEvidenceService
{
    public function __construct(private BrainPerimeterQueryService $perimeters) {}

    /**
     * @param  list<array{item_id: string, revision_id: string, anchor?: string}>  $references
     * @return list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null
     */
    public function readable(array $references, string $organisationId, PerimeterData $perimeter): ?array
    {
        return $this->readableSets([$references], $organisationId, $perimeter)[0];
    }

    /**
     * The same for the evidence of many lessons, with one read for all of them.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, list<array{item_id: string, revision_id: string, anchor?: string}>>  $sets
     * @return array<TKey, list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null>
     */
    public function readableSets(array $sets, string $organisationId, PerimeterData $perimeter): array
    {
        $valid = array_filter($sets, static fn (array $references): bool => $references !== [] && count($references) <= 3
            && count(array_unique(array_column($references, 'item_id'))) === count($references));
        $all = array_merge(...array_values($valid));
        if ($all === []) {
            return array_map(static fn (): null => null, $sets);
        }

        $itemIds = array_values(array_unique(array_column($all, 'item_id')));
        $revisionIds = array_values(array_unique(array_column($all, 'revision_id')));
        $currentPins = DB::table('vault_version_items')->useWritePdo()->where('vault_version_id', $this->latestVaultId($organisationId))
            ->whereIn('item_id', $itemIds)->pluck('item_revision_id', 'item_id');
        $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
            ->where('organisation_id', $organisationId)->whereIn('id', $itemIds)
            ->where(fn ($normal) => $normal->where('path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                ->orWhereIn('source_id', Source::query()->where('provider', '<>', SourceProviderEnum::Native->value)->select('id')))
            ->where('status', ItemStatusEnum::Active->value)->whereNull('personal_data_consent_id')->get()->keyBy('id');
        $revisions = $this->perimeters->restrict(ItemRevision::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $revisionIds)
            ->where('organisation_id', $organisationId)->whereIn('id', $revisionIds)
            ->whereNull('withdrawn_at')->whereNull('personal_data_consent_id')->get()->keyBy('id');

        $records = [];
        foreach ($sets as $key => $references) {
            $records[$key] = isset($valid[$key]) ? $this->records($references, $items, $revisions, $currentPins) : null;
        }

        return $records;
    }

    /**
     * @param  list<array{item_id: string, revision_id: string, anchor?: string}>  $references
     * @param  Collection<array-key, Item>  $items  Readable ones, by ID.
     * @param  Collection<array-key, ItemRevision>  $revisions  Readable ones, by ID.
     * @param  Collection<array-key, mixed>  $currentPins  Current revision ID, by item ID.
     * @return list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null
     */
    private function records(array $references, Collection $items, Collection $revisions, Collection $currentPins): ?array
    {
        $records = [];
        foreach ($references as $reference) {
            $item = $items->get($reference['item_id']);
            $revision = $revisions->get($reference['revision_id']);
            $anchor = $reference['anchor'] ?? null;
            if ($item === null || $revision === null
                || $currentPins->get($item->id) !== $revision->id
                || $revision->item_id !== $item->id || $revision->getRawOriginal('source_id') !== $item->source_id
                || (int) $revision->getRawOriginal('revision_generation') !== (int) $item->getRawOriginal('revision_generation')
                || ($revision->metadata['item']['content_hash'] ?? null) !== $item->content_hash
                || ($anchor !== null && ! $this->hasAnchor($revision, $anchor))) {
                return null;
            }
            $title = $revision->metadata['item']['title'] ?? null;
            $records[] = [...$reference, 'title' => is_string($title) ? $title : $item->title];
        }

        return $records;
    }

    /**
     * Pin a record at its current revision, when the reader may see both.
     *
     * @return array{item_id: string, revision_id: string}|null
     */
    public function pin(Item $item, PerimeterData $perimeter): ?array
    {
        $revisionId = DB::table('vault_version_items')->useWritePdo()->where('vault_version_id', $this->latestVaultId($item->organisation_id))
            ->where('item_id', $item->id)->value('item_revision_id');
        if (! is_string($revisionId)) {
            return null;
        }
        $pin = ['item_id' => $item->id, 'revision_id' => $revisionId];

        return $this->readable([$pin], $item->organisation_id, $perimeter) === null ? null : $pin;
    }

    private function latestVaultId(string $organisationId): mixed
    {
        return VaultVersion::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->whereNotNull('sequence')->orderByDesc('sequence')->value('id');
    }

    private function hasAnchor(ItemRevision $revision, string $anchor): bool
    {
        return in_array($anchor, array_column($revision->metadata['sections'], 'anchor'), true)
            || ($revision->getRawOriginal('native_markdown') !== null && ItemSection::query()->useWritePdo()
                ->where('item_id', $revision->item_id)->where('anchor', $anchor)->exists());
    }
}
