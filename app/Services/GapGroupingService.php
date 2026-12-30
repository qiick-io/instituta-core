<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GapReport;
use Illuminate\Support\Collection;

/**
 * Groups similar gap reports and folds exact duplicates (#753) without a model: the same reports
 * always give the same groups. A report joins by its likeness to the group's oldest report only, so
 * a chain of near matches cannot pull unrelated topics together.
 */
final class GapGroupingService
{
    public const int MAX_GROUP_SIZE = 25;

    private const float MIN_OVERLAP_WITH_SHARED_ITEM = 0.5;

    public function __construct(
        private readonly TextSimilarityService $text = new TextSimilarityService,
    ) {}

    /**
     * @param  Collection<int, GapReport>  $gapReports  Open reports with `related` already limited to what the caller may see.
     * @return list<array{reports: non-empty-list<GapReport>, duplicate_ids: list<string>}> Each group oldest first, groups by their oldest report.
     */
    public function group(Collection $gapReports): array
    {
        $members = [];
        $duplicateIds = [];
        $leadWords = [];
        $leadItems = [];
        $leadsByKindAndWord = [];

        foreach ($this->duplicateSets($gapReports) as $reports) {
            $words = $this->words($reports[0]);
            $items = $this->relatedItems($reports[0]);
            $kind = $reports[0]->kind->value;
            // A match must share at least one word with the lead. Keep the oldest possible match first.
            $positions = [];
            foreach (array_keys($words) as $word) {
                $positions += $leadsByKindAndWord[$kind][$word] ?? [];
            }
            ksort($positions);
            $position = array_find_key($positions, fn (true $present, int $candidate): bool => count($members[$candidate]) + count($reports) <= self::MAX_GROUP_SIZE
                && $this->isSimilar($leadWords[$candidate], $words, array_intersect_key($leadItems[$candidate], $items) !== []));
            if ($position === null) {
                $position = count($members);
                foreach (array_keys($words) as $word) {
                    $leadsByKindAndWord[$kind][$word][$position] = true;
                }
            }

            $members[$position] = [...($members[$position] ?? []), ...$reports];
            $duplicateIds[$position] = [...($duplicateIds[$position] ?? []), ...array_map(static fn (GapReport $duplicate): string => $duplicate->id, array_slice($reports, 1))];
            // The oldest report stays the lead that later ones are compared with.
            $leadWords[$position] ??= $words;
            $leadItems[$position] ??= $items;
        }

        $groups = [];
        foreach ($members as $position => $reports) {
            $groups[] = ['reports' => $reports, 'duplicate_ids' => $duplicateIds[$position]];
        }

        return $groups;
    }

    /**
     * Exact duplicates have the same kind, normalised summary and visible related items. A set
     * larger than a group continues in another one.
     *
     * @param  Collection<int, GapReport>  $gapReports
     * @return list<non-empty-list<GapReport>>
     */
    private function duplicateSets(Collection $gapReports): array
    {
        $sets = [];

        foreach ($gapReports->sortBy([['created_at', 'asc'], ['id', 'asc']]) as $gapReport) {
            $related = array_keys($this->relatedItems($gapReport));
            sort($related);
            $sets[json_encode([$gapReport->kind->value, $this->text->normalise($gapReport->summary), $related], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)][] = $gapReport;
        }

        $chunks = array_merge(...array_map(static fn (array $set): array => array_chunk($set, self::MAX_GROUP_SIZE), array_values($sets)));
        usort($chunks, static fn (array $left, array $right): int => [$left[0]->created_at, $left[0]->id] <=> [$right[0]->created_at, $right[0]->id]);

        return $chunks;
    }

    /**
     * @param  array<string, true>  $left
     * @param  array<string, true>  $right
     */
    private function isSimilar(array $left, array $right, bool $hasSharedItem): bool
    {
        return $this->text->overlap($left, $right) >= ($hasSharedItem ? self::MIN_OVERLAP_WITH_SHARED_ITEM : TextSimilarityService::MIN_OVERLAP);
    }

    /** @return array<string, true> The distinct words of the summary and question. */
    private function words(GapReport $gapReport): array
    {
        return $this->text->words($gapReport->summary.' '.$gapReport->question);
    }

    /** @return array<string, true> */
    private function relatedItems(GapReport $gapReport): array
    {
        return array_fill_keys(array_column($gapReport->related ?? [], 'item'), true);
    }
}
