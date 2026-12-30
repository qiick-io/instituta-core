<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Support\Str;

/**
 * The sources under an assistant answer, taken from the citations the brain tools returned, never
 * from the model's text: a path the model writes but no tool returned is not shown.
 *
 * Every citation is authorized for the reader against what it names: a native revision must be
 * readable at the cited path, and a Git item must be readable at the cited path now.
 */
final readonly class AssistantSourceService
{
    /** Enough for one answer; more links stop being read. */
    private const int MAX_SOURCES = 20;

    private const int SHORT_REVISION_LENGTH = 8;

    public function __construct(private BrainPerimeterQueryService $perimeters) {}

    /**
     * @param  iterable<mixed>  $toolResults  The `result` of each tool call: the JSON a brain tool returned.
     * @return list<array{url: string, title: string, path: string, section: string|null, commit: string|null, revision_id: string|null}>
     */
    public function fromToolResults(PerimeterData $perimeter, iterable $toolResults): array
    {
        $citations = $this->citations($toolResults);
        $itemIds = $this->authorizedItemIds($perimeter, $citations);

        $sources = [];
        foreach ($citations as $key => $citation) {
            $itemId = $itemIds[$key] ?? null;
            if ($itemId === null) {
                continue;
            }

            $fragment = $citation['section'] !== null ? '#'.str_replace('%2F', '/', rawurlencode($citation['section'])) : '';
            $sources[] = [
                'url' => route('explorer.show', ['item' => $itemId]).$fragment,
                'title' => $citation['path'].($citation['section'] !== null ? '#'.$citation['section'] : '').$this->revisionLabel($citation['commit'], $citation['revision_id']),
                'path' => $citation['path'],
                'section' => $citation['section'],
                'commit' => $citation['commit'],
                'revision_id' => $citation['revision_id'],
            ];

            if (count($sources) === self::MAX_SOURCES) {
                break;
            }
        }

        return $sources;
    }

    /** The Git commit or native revision the tool read, short, as the brain shows it. */
    private function revisionLabel(?string $commit, ?string $revisionId): string
    {
        $revision = $commit ?? $revisionId;

        return $revision === null ? '' : ' @ '.substr($revision, 0, self::SHORT_REVISION_LENGTH);
    }

    /**
     * @param  iterable<mixed>  $toolResults
     * @return array<string, array{source: string, stable_key: string, path: string, section: string|null, commit: string|null, revision_id: string|null}>
     */
    private function citations(iterable $toolResults): array
    {
        $citations = [];
        foreach ($toolResults as $result) {
            $decoded = is_string($result) ? json_decode($result, true) : $result;
            if (is_array($decoded)) {
                $this->collect($decoded, $citations);
            }
        }

        return $citations;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, array{source: string, stable_key: string, path: string, section: string|null, commit: string|null, revision_id: string|null}>  $citations
     */
    private function collect(array $node, array &$citations): void
    {
        $citation = $node['citation'] ?? null;
        if (is_array($citation) && is_string($citation['uri'] ?? null) && is_string($citation['path'] ?? null)
            && preg_match('~^instituta://items/([^/]+)/([^/]+)$~D', $citation['uri'], $parts) === 1 && Str::isUuid($parts[1])) {
            // A section read cites the document; the anchor beside the citation names the section.
            $section = $citation['section'] ?? $node['anchor'] ?? null;
            $section = is_string($section) && $section !== '' ? $section : null;
            $revisionId = is_string($citation['revision_id'] ?? null) && Str::isUuid($citation['revision_id']) ? strtolower($citation['revision_id']) : null;
            // The path is part of the key: a Git item read at two paths is authorized at each of them.
            $citations[$citation['uri'].'#'.$section.'@'.$revisionId.'|'.$citation['path']] ??= [
                'source' => strtolower($parts[1]),
                'stable_key' => rawurldecode($parts[2]),
                'path' => $citation['path'],
                'section' => $section,
                'commit' => is_string($citation['commit'] ?? null) ? $citation['commit'] : null,
                'revision_id' => $revisionId,
            ];
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collect($value, $citations);
            }
        }
    }

    /**
     * The item to link for each citation the reader may read now, keyed like the citations.
     *
     * @param  array<string, array{source: string, stable_key: string, path: string, revision_id: string|null}>  $citations
     * @return array<string, string>
     */
    private function authorizedItemIds(PerimeterData $perimeter, array $citations): array
    {
        $revisionIds = array_values(array_unique(array_filter(array_column($citations, 'revision_id'))));
        $revisions = [];
        if ($revisionIds !== []) {
            $rows = $this->perimeters->restrict(ItemRevision::query(), $perimeter, recordIds: $revisionIds)
                ->whereIn('item_revisions.id', $revisionIds)
                ->whereNull('item_revisions.withdrawn_at')
                ->get(['item_revisions.id', 'item_revisions.item_id', 'item_revisions.source_id', 'item_revisions.stable_key', 'item_revisions.path']);
            foreach ($rows as $row) {
                $revisions[strtolower((string) $row->id)] = $row;
            }
        }

        $bySource = [];
        foreach ($citations as $citation) {
            if ($citation['revision_id'] === null) {
                $bySource[$citation['source']][] = $citation['stable_key'];
            }
        }
        $items = [];
        if ($bySource !== []) {
            $query = Item::query()->withinPerimeter($perimeter)->where(function ($query) use ($bySource): void {
                foreach ($bySource as $sourceId => $keys) {
                    $query->orWhere(fn ($inner) => $inner->where('items.source_id', $sourceId)->whereIn('items.stable_key', array_values(array_unique($keys))));
                }
            });
            foreach ($query->get(['items.id', 'items.source_id', 'items.stable_key', 'items.path']) as $item) {
                $items[strtolower((string) $item->source_id).'/'.$item->stable_key] = $item;
            }
        }

        $authorized = [];
        foreach ($citations as $key => $citation) {
            $record = $citation['revision_id'] !== null
                ? $revisions[$citation['revision_id']] ?? null
                : $items[$citation['source'].'/'.$citation['stable_key']] ?? null;

            // The cited location must be the one the reader may read, not a later or earlier one.
            if ($record !== null && strtolower((string) $record->source_id) === $citation['source']
                && $record->getAttribute('stable_key') === $citation['stable_key'] && $record->getAttribute('path') === $citation['path']) {
                $authorized[$key] = (string) ($record instanceof ItemRevision ? $record->item_id : $record->id);
            }
        }

        return $authorized;
    }
}
