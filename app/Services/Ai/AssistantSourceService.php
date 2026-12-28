<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use Illuminate\Support\Str;

/**
 * The sources under an assistant answer, taken from the citations the brain tools returned, never
 * from the model's text: a path the model writes but no tool returned is not shown. Each source
 * links to the item in the brain and only if the reader can still see it.
 */
final class AssistantSourceService
{
    /** Enough for one answer; more links stop being read. */
    private const int MAX_SOURCES = 20;

    private const int SHORT_REVISION_LENGTH = 8;

    /**
     * @param  iterable<mixed>  $toolResults  The `result` of each tool call: the JSON a brain tool returned.
     * @return list<array{url: string, title: string, path: string, section: string|null, commit: string|null, revision_id: string|null}>
     */
    public function fromToolResults(PerimeterData $perimeter, iterable $toolResults): array
    {
        $citations = [];
        foreach ($toolResults as $result) {
            $decoded = is_string($result) ? json_decode($result, true) : $result;
            if (is_array($decoded)) {
                $this->collect($decoded, $citations);
            }
        }

        if ($citations === []) {
            return [];
        }

        $itemIds = $this->visibleItemIds($perimeter, $citations);
        $sources = [];
        foreach ($citations as $citation) {
            $itemId = $itemIds[$citation['source'].'/'.$citation['stable_key']] ?? null;
            if ($itemId === null) {
                continue;
            }

            $sources[] = [
                'url' => route('explorer.show', ['item' => $itemId]).($citation['section'] !== null ? '#'.rawurlencode($citation['section']) : ''),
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
     * The sources of a stored answer, from the tool results in its `steps`.
     *
     * @return list<array{url: string, title: string, path: string, section: string|null, commit: string|null, revision_id: string|null}>
     */
    public function fromStoredSteps(PerimeterData $perimeter, mixed $steps): array
    {
        $steps = is_string($steps) ? json_decode($steps, true) : $steps;
        $results = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            // The SDK keeps results in `tool_results`; the conversation store folds them into `tool_calls`.
            foreach (['tool_results', 'tool_calls'] as $key) {
                foreach (is_array($step) && is_array($step[$key] ?? null) ? $step[$key] : [] as $toolResult) {
                    if (is_array($toolResult) && array_key_exists('result', $toolResult)) {
                        $results[] = $toolResult['result'];
                    }
                }
            }
        }

        return $this->fromToolResults($perimeter, $results);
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
            $section = is_string($citation['section'] ?? null) && $citation['section'] !== '' ? $citation['section'] : null;
            $citations[$citation['uri'].'#'.$section] ??= [
                'source' => strtolower($parts[1]),
                'stable_key' => rawurldecode($parts[2]),
                'path' => $citation['path'],
                'section' => $section,
                'commit' => is_string($citation['commit'] ?? null) ? $citation['commit'] : null,
                'revision_id' => is_string($citation['revision_id'] ?? null) ? $citation['revision_id'] : null,
            ];
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collect($value, $citations);
            }
        }
    }

    /**
     * @param  array<string, array{source: string, stable_key: string}>  $citations
     * @return array<string, string> Item IDs by "source/stable_key", only inside the perimeter.
     */
    private function visibleItemIds(PerimeterData $perimeter, array $citations): array
    {
        $bySource = [];
        foreach ($citations as $citation) {
            $bySource[$citation['source']][] = $citation['stable_key'];
        }

        $query = Item::query()->withinPerimeter($perimeter)->where(function ($query) use ($bySource): void {
            foreach ($bySource as $sourceId => $keys) {
                $query->orWhere(fn ($inner) => $inner->where('items.source_id', $sourceId)->whereIn('items.stable_key', array_values(array_unique($keys))));
            }
        });

        $ids = [];
        foreach ($query->get(['items.id', 'items.source_id', 'items.stable_key']) as $item) {
            $ids[strtolower((string) $item->source_id).'/'.$item->stable_key] = (string) $item->id;
        }

        return $ids;
    }
}
