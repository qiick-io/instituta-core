<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GapReport;
use Illuminate\Support\Collection;
use Normalizer;

/**
 * Groups similar gap reports and folds exact duplicates (#753) without a model: the same reports
 * always give the same groups. A report joins by its likeness to the group's oldest report only, so
 * a chain of near matches cannot pull unrelated topics together.
 */
final class GapGroupingService
{
    public const int MAX_GROUP_SIZE = 25;

    private const float MIN_OVERLAP_WITH_SHARED_ITEM = 0.5;

    private const float MIN_OVERLAP = 0.7;

    // shortcut: only the start of a long text is compared, raise this if long questions stop grouping.
    private const int MAX_COMPARED_CHARACTERS = 1000;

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

        foreach ($this->duplicateSets($gapReports) as $reports) {
            $words = $this->words($reports[0]);
            $items = $this->relatedItems($reports[0]);
            $position = array_find_key($members, fn (array $group, int $candidate): bool => $group[0]->kind === $reports[0]->kind
                && count($group) + count($reports) <= self::MAX_GROUP_SIZE
                && $this->isSimilar($leadWords[$candidate], $words, array_intersect_key($leadItems[$candidate], $items) !== [])) ?? count($members);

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
            $sets[json_encode([$gapReport->kind->value, $this->normalise($gapReport->summary), $related], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)][] = $gapReport;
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
        $distinct = count($left + $right);

        return $distinct > 0
            && count(array_intersect_key($left, $right)) / $distinct >= ($hasSharedItem ? self::MIN_OVERLAP_WITH_SHARED_ITEM : self::MIN_OVERLAP);
    }

    /** @return array<string, true> The distinct words of the summary and question. */
    private function words(GapReport $gapReport): array
    {
        $text = $this->normalise(mb_substr($gapReport->summary.' '.$gapReport->question, 0, self::MAX_COMPARED_CHARACTERS));

        // Prefixed so PHP keeps numeric words as string keys.
        return array_fill_keys(array_map(static fn (string $word): string => 'w:'.$word, preg_split('/ /', $text, flags: PREG_SPLIT_NO_EMPTY) ?: []), true);
    }

    /** @return array<string, true> */
    private function relatedItems(GapReport $gapReport): array
    {
        return array_fill_keys(array_column($gapReport->related ?? [], 'item'), true);
    }

    private function normalise(string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);
        $folded = mb_strtolower(is_string($normalised) ? $normalised : $text);

        // Text made of punctuation only keeps its own identity.
        return trim((string) preg_replace('/[\p{P}\p{Z}\s]+/u', ' ', $folded)) ?: $folded;
    }
}
