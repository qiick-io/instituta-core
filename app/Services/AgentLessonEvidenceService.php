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
    /** What the sync computes for an item. The frontmatter is compared without its derived tags. */
    private const array DERIVED_ITEM_FIELDS = ['commit', 'token_estimate', 'frontmatter'];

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
        return $this->evidenceSets($sets, $organisationId, $perimeter);
    }

    /**
     * Approval pins need live evidence integrity even for readers who cannot see the supporting cases.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, list<array{item_id: string, revision_id: string, anchor?: string}>>  $sets
     * @return list<TKey>
     */
    public function validSetKeys(array $sets, string $organisationId): array
    {
        return array_keys(array_filter($this->evidenceSets($sets, $organisationId, null)));
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, list<array{item_id: string, revision_id: string, anchor?: string}>>  $sets
     * @return array<TKey, list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null>
     */
    private function evidenceSets(array $sets, string $organisationId, ?PerimeterData $perimeter): array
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
        $items = Item::query()->useWritePdo()->where('organisation_id', $organisationId)->whereIn('id', $itemIds)
            ->where(fn ($normal) => $normal->where('path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                ->orWhereIn('source_id', Source::query()->where('provider', '<>', SourceProviderEnum::Native->value)->select('id')))
            ->whereNull('personal_data_consent_id');
        $revisions = ItemRevision::query()->useWritePdo()->where('organisation_id', $organisationId)->whereIn('id', $revisionIds)
            ->whereNull('withdrawn_at')->whereNull('personal_data_consent_id');
        if ($perimeter !== null) {
            $this->perimeters->restrict($items, $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
                ->where('status', ItemStatusEnum::Active->value);
            $this->perimeters->restrict($revisions, $perimeter, shouldUseRecordLookup: true, recordIds: $revisionIds);
        }
        $items = $items->get()->keyBy('id');
        $revisions = $revisions->get()->keyBy('id');
        $newerIds = $currentPins->diff($revisionIds)->values()->all();
        $current = $newerIds === [] ? $revisions : $revisions->union(ItemRevision::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->whereIn('id', $newerIds)->whereNull('withdrawn_at')->whereNull('personal_data_consent_id')->get()->keyBy('id'));

        $records = [];
        foreach ($sets as $key => $references) {
            $records[$key] = isset($valid[$key]) ? $this->records($references, $items, $revisions, $currentPins, $current) : null;
        }

        return $records;
    }

    /**
     * @param  list<array{item_id: string, revision_id: string, anchor?: string}>  $references
     * @param  Collection<array-key, Item>  $items  Readable ones, by ID.
     * @param  Collection<array-key, ItemRevision>  $revisions  Readable ones, by ID.
     * @param  Collection<array-key, mixed>  $currentPins  Current revision ID, by item ID.
     * @param  Collection<array-key, ItemRevision>  $current  Current revisions, by ID.
     * @return list<array{item_id: string, revision_id: string, anchor?: string, title: string}>|null
     */
    private function records(array $references, Collection $items, Collection $revisions, Collection $currentPins, Collection $current): ?array
    {
        $records = [];
        foreach ($references as $reference) {
            $item = $items->get($reference['item_id']);
            $revision = $revisions->get($reference['revision_id']);
            $anchor = $reference['anchor'] ?? null;
            if ($item === null || $revision === null
                || ! $this->hasSameContent($revision, $current->get($currentPins->get($item->id)))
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

    /** A sync also writes a new revision when only the data it derives changed. The record then still says what was reviewed. */
    private function hasSameContent(ItemRevision $pinned, ?ItemRevision $current): bool
    {
        return $current !== null && ($current->id === $pinned->id || $this->authoredContent($current) === $this->authoredContent($pinned));
    }

    /**
     * The text, frontmatter and access of a record. Section text for search, blocks and resolved links are derived from these.
     *
     * @return array<string, mixed>
     */
    private function authoredContent(ItemRevision $revision): array
    {
        $item = array_diff_key($revision->metadata['item'], array_flip(self::DERIVED_ITEM_FIELDS));
        ksort($item);
        // A native revision keeps its Markdown, so only a decision from Git leaves out its rejected options.
        $isGitDecision = $revision->getRawOriginal('native_markdown') === null && ($revision->metadata['item']['type'] ?? null) === 'decision';
        $frontmatter = Item::authoredFrontmatter($revision->metadata['item']['frontmatter'] ?? null, $isGitDecision);

        return [
            'item' => $item,
            // Decoded, because only the text that lost its tags was formatted by PHP.
            'frontmatter' => $frontmatter === null ? null : json_decode($frontmatter, true, flags: JSON_THROW_ON_ERROR),
            'sections' => array_map(static fn (array $section): array => [
                $section['anchor'], $section['heading'], $section['level'], $section['position'], $section['markdown'] ?? $section['body'],
            ], $revision->metadata['sections']),
            'tables' => $revision->metadata['tables'],
        ];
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
