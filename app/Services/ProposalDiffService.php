<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Proposal;
use App\Services\Authorization\BrainPerimeterQueryService;

/**
 * What a proposal would change, line by line, so a person reviews a diff instead of approving
 * blind (#200). "Current" is the indexed content now (the section's markdown, or the item's
 * sections joined for a whole-file change; frontmatter is not indexed, so it is not shown).
 *
 * A plain longest-common-subsequence diff: brain files are small, and no diff library is a
 * production dependency. Above {@see self::MAX_SHOWN_LINES} lines per side it returns no lines.
 */
final class ProposalDiffService
{
    private const int MAX_LINES = 1500;

    /** Above every native document. A larger repository file is reviewed in its pull request. */
    private const int MAX_SHOWN_LINES = 70_000;

    public function __construct(private readonly ProposalTextScanService $scan = new ProposalTextScanService) {}

    /**
     * @param  Item|null  $visibleItem  The changed item, when the caller already read it inside the perimeter.
     * @return array{
     *     current: string|null,
     *     proposed: string|null,
     *     is_large: bool,
     *     is_too_large: bool,
     *     lines: list<array{type: 'same'|'added'|'removed', text: string}>
     * }
     */
    public function forProposal(Proposal $proposal, ?PerimeterData $perimeter = null, ?Item $visibleItem = null): array
    {
        $isNative = $proposal->source()->where('provider', SourceProviderEnum::Native)->exists();
        if ($isNative && $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied) {
            $current = $this->revisionText($proposal, $perimeter, $proposal->base_revision_id);
            $proposed = $this->revisionText($proposal, $perimeter, $proposal->item_revision_id);
        } else {
            $current = $proposal->action === ProposalActionEnum::Create ? null : $this->currentText($proposal, $isNative, $perimeter, $visibleItem);
            $proposed = match ($proposal->action) {
                ProposalActionEnum::Delete => null,
                ProposalActionEnum::Restore => $this->revisionText($proposal, $perimeter, $proposal->restore_revision_id),
                // A metadata-only update keeps the text as it is (#219).
                ProposalActionEnum::Update => ($proposal->body ?? '') === '' ? $current : rtrim((string) $proposal->body),
                default => rtrim($proposal->body ?? ''),
            };
        }

        $currentLines = $this->splitLines($current);
        $proposedLines = $this->splitLines($proposed);
        $longest = max(count($currentLines), count($proposedLines));
        $isTooLarge = $longest > self::MAX_SHOWN_LINES;

        return [
            'current' => $current,
            'proposed' => $proposed,
            'is_large' => $longest > self::MAX_LINES,
            'is_too_large' => $isTooLarge,
            'lines' => $isTooLarge ? [] : $this->diffLines($currentLines, $proposedLines),
        ];
    }

    /**
     * Characters that do not show are written out, so a hidden instruction cannot pass a review.
     *
     * @param  list<array{type: 'same'|'added'|'removed', text: string}>  $lines
     * @return list<array{type: 'same'|'added'|'removed', text: string}>
     */
    public function visibleLines(array $lines): array
    {
        return array_map(fn (array $line): array => ['type' => $line['type'], 'text' => $this->scan->visible($line['text'])], $lines);
    }

    /** @return list<string> */
    private function splitLines(?string $text): array
    {
        return $text === null || $text === '' ? [] : explode("\n", str_replace("\r\n", "\n", $text));
    }

    private function currentText(Proposal $proposal, bool $isNative, ?PerimeterData $perimeter, ?Item $visibleItem): ?string
    {
        if ($isNative && $perimeter === null) {
            return null;
        }

        $items = $isNative
            ? app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter)
            : Item::query();
        $item = $visibleItem ?? $items
            ->where('organisation_id', $proposal->organisation_id)
            ->where('stable_key', $proposal->stable_key)
            ->when($proposal->source_id !== null, fn ($query) => $query->where('source_id', $proposal->source_id))
            ->widestScopeFirst()
            ->first();

        if (! $item instanceof Item) {
            return null;
        }

        if ($proposal->section_anchor !== null) {
            /** @var ItemSection|null $section */
            $section = $item->sections()->where('anchor', $proposal->section_anchor)->first();

            return $section?->markdown;
        }

        return $item->sections()
            ->orderBy('position')
            ->pluck('markdown')
            ->filter(fn (mixed $markdown): bool => is_string($markdown) && $markdown !== '')
            ->implode("\n\n");
    }

    private function revisionText(Proposal $proposal, ?PerimeterData $perimeter, ?string $revisionId): ?string
    {
        return $perimeter === null || $revisionId === null ? null
            : app(BrainPerimeterQueryService::class)->restrict(ItemRevision::query(), $perimeter)
                ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)
                ->where('stable_key', $proposal->stable_key)->where('path', $proposal->path)
                ->whereKey($revisionId)->value('native_markdown');
    }

    /**
     * @param  list<string>  $currentLines
     * @param  list<string>  $proposedLines
     * @return list<array{type: 'same'|'added'|'removed', text: string}>
     */
    private function diffLines(array $currentLines, array $proposedLines): array
    {
        // Most edits touch a few lines. Only the part between the equal ends needs the quadratic table.
        $start = 0;
        $shortest = min(count($currentLines), count($proposedLines));
        while ($start < $shortest && $currentLines[$start] === $proposedLines[$start]) {
            $start++;
        }

        $end = 0;
        while ($end < $shortest - $start && $currentLines[count($currentLines) - 1 - $end] === $proposedLines[count($proposedLines) - 1 - $end]) {
            $end++;
        }

        $same = static fn (string $text): array => ['type' => 'same', 'text' => $text];

        return [
            ...array_map($same, array_slice($currentLines, 0, $start)),
            ...$this->changedLines(
                array_slice($currentLines, $start, count($currentLines) - $start - $end),
                array_slice($proposedLines, $start, count($proposedLines) - $start - $end),
            ),
            ...array_map($same, array_slice($currentLines, count($currentLines) - $end)),
        ];
    }

    /**
     * @param  list<string>  $currentLines
     * @param  list<string>  $proposedLines
     * @return list<array{type: 'same'|'added'|'removed', text: string}>
     */
    private function changedLines(array $currentLines, array $proposedLines): array
    {
        $currentCount = count($currentLines);
        $proposedCount = count($proposedLines);
        if ($currentCount * $proposedCount > self::MAX_LINES ** 2) {
            // Too much to match line by line. Everything out and everything in is still the complete change.
            return [
                ...array_map(static fn (string $text): array => ['type' => 'removed', 'text' => $text], $currentLines),
                ...array_map(static fn (string $text): array => ['type' => 'added', 'text' => $text], $proposedLines),
            ];
        }

        // commonLengths[i][j]: longest common subsequence of the suffixes from i and j.
        $commonLengths = array_fill(0, $currentCount + 1, array_fill(0, $proposedCount + 1, 0));
        for ($currentIndex = $currentCount - 1; $currentIndex >= 0; $currentIndex--) {
            for ($proposedIndex = $proposedCount - 1; $proposedIndex >= 0; $proposedIndex--) {
                $commonLengths[$currentIndex][$proposedIndex] = $currentLines[$currentIndex] === $proposedLines[$proposedIndex]
                    ? $commonLengths[$currentIndex + 1][$proposedIndex + 1] + 1
                    : max($commonLengths[$currentIndex + 1][$proposedIndex], $commonLengths[$currentIndex][$proposedIndex + 1]);
            }
        }

        $lines = [];
        $currentIndex = 0;
        $proposedIndex = 0;

        while ($currentIndex < $currentCount && $proposedIndex < $proposedCount) {
            if ($currentLines[$currentIndex] === $proposedLines[$proposedIndex]) {
                $lines[] = ['type' => 'same', 'text' => $currentLines[$currentIndex]];
                $currentIndex++;
                $proposedIndex++;
            } elseif ($commonLengths[$currentIndex + 1][$proposedIndex] >= $commonLengths[$currentIndex][$proposedIndex + 1]) {
                $lines[] = ['type' => 'removed', 'text' => $currentLines[$currentIndex]];
                $currentIndex++;
            } else {
                $lines[] = ['type' => 'added', 'text' => $proposedLines[$proposedIndex]];
                $proposedIndex++;
            }
        }

        for (; $currentIndex < $currentCount; $currentIndex++) {
            $lines[] = ['type' => 'removed', 'text' => $currentLines[$currentIndex]];
        }

        for (; $proposedIndex < $proposedCount; $proposedIndex++) {
            $lines[] = ['type' => 'added', 'text' => $proposedLines[$proposedIndex]];
        }

        return $lines;
    }
}
