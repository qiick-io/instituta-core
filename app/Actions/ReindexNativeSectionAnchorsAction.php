<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\SectionData;
use App\Brain\Support\IndexStringService;
use App\Brain\Support\MarkdownStructureParser;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/** Repairs native live indexes after the anchor change, using their published Markdown. */
final readonly class ReindexNativeSectionAnchorsAction
{
    public const string MARKER_KEY = 'native_section_anchors_reindexed';

    private const array MARKER = ['scope' => 'instance', 'scope_id' => '', 'group' => 'upgrades', 'key' => self::MARKER_KEY];

    public function __construct(
        private MarkdownStructureParser $markdown,
        private IndexNativeItemSectionsAction $index,
    ) {}

    public function execute(): void
    {
        if (Setting::query()->useWritePdo()->where(self::MARKER)->exists()) {
            return;
        }

        $items = Item::query()->useWritePdo()->whereNotNull('native_text_hash')
            ->whereRelation('source', 'provider', SourceProviderEnum::Native->value)
            ->whereHas('sections', static fn ($sections) => $sections->whereNull('lesson_revision_id'));

        foreach ($items->select(['id', 'organisation_id'])->lazyById() as $candidate) {
            DB::transaction(fn () => $this->reindex($candidate), attempts: 3);
        }

        // Mark completion only after all item transactions have committed. A retry skips repaired items.
        Setting::query()->firstOrCreate(self::MARKER, ['value' => true]);
    }

    private function reindex(Item $candidate): void
    {
        // Native publication and erasure take the organisation lock before changing the current revision.
        if (Organisation::query()->lockForUpdate()->find($candidate->organisation_id) === null) {
            return;
        }

        $item = Item::query()->where('organisation_id', $candidate->organisation_id)->lockForUpdate()->find($candidate->id);
        if ($item === null) {
            return;
        }

        $stored = $item->sections()->whereNull('lesson_revision_id')->orderBy('position')->get(['anchor', 'heading']);
        // Some native records, including agent lessons, deliberately have no live sections.
        if ($stored->isEmpty()) {
            return;
        }

        $markdown = ItemRevision::query()->where('organisation_id', $item->organisation_id)
            ->where('source_id', $item->source_id)->where('item_id', $item->id)->where('binding_generation', 0)
            ->where('revision_generation', $item->getRawOriginal('revision_generation'))
            ->whereNull('withdrawn_at')->value('native_markdown');
        if (! is_string($markdown)) {
            return;
        }

        $sections = $this->markdown->parse($markdown, $item->path)['sections'];
        $parsed = array_map(static fn (SectionData $section): array => [$section->anchor, IndexStringService::fit($section->heading)], $sections);
        if ($stored->map(static fn (ItemSection $section): array => [$section->anchor, $section->heading])->all() !== $parsed) {
            $this->index->execute($item, $sections);
        }
    }
}
