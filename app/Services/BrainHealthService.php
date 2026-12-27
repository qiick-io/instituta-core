<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Data\RejectedOptionData;
use App\Brain\Enums\ItemStatusEnum;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Product;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The brain's health (#231): what the last syncs left wrong, read from the index they wrote, so
 * it always matches the latest sync. Reader issues and skipped files come from each source's
 * last sync report; broken internal links, `superseded_by` pointing nowhere, several active
 * entries claiming one resolution key in the same scope, and overdue reviews from the index.
 * Every issue names its item and path and suggests a fix.
 */
final class BrainHealthService
{
    public const string CODE_READER_ISSUE = 'reader_issue';

    public const string CODE_SKIPPED_FILE = 'skipped_file';

    public const string CODE_BROKEN_LINK = 'broken_link';

    public const string CODE_MISSING_SUPERSEDED_BY = 'missing_superseded_by';

    public const string CODE_DUPLICATE_RESOLUTION_KEY = 'duplicate_resolution_key';

    public const string CODE_REVIEW_OVERDUE = 'review_overdue';

    /** A malformed list gives no warnings, so the owner must learn about it here. */
    public const string CODE_INVALID_REJECTED_OPTIONS = 'invalid_rejected_options';

    /**
     * @return array{issues: list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>, counts: array<string, int>, error_count: int, warning_count: int, skipped_file_count: int|null}
     */
    public function check(PerimeterData $perimeter): array
    {
        $items = Item::query()->withinPerimeter($perimeter)->get([
            'id', 'organisation_id', 'company_id', 'product_id', 'path', 'stable_key', 'type', 'status', 'superseded_by', 'resolution_key', 'review_date', 'frontmatter',
        ]);
        $canReadReports = app(BrainPerimeterQueryService::class)->allowsUnrestrictedScope(
            $perimeter, BrainResourceRegistryService::READ,
        );

        // Sync reports cover whole sources, paths in every area: not for a limited perimeter (#334).
        $reports = $canReadReports ? $this->sourceReportIssues($perimeter) : null;
        $issues = [
            ...($reports['issues'] ?? []),
            ...$this->brokenLinks($items),
            ...$this->missingSupersededBy($perimeter, $items),
            ...$this->duplicateResolutionKeys($items),
            ...$this->overdueReviews($items),
            ...$this->invalidRejectedOptions($items),
        ];

        $counts = array_count_values(array_column($issues, 'code'));
        $severities = array_count_values(array_column($issues, 'severity'));

        return [
            'issues' => $issues,
            'counts' => $counts,
            'error_count' => $severities['error'] ?? 0,
            'warning_count' => $severities['warning'] ?? 0,
            'skipped_file_count' => $reports['skipped_file_count'] ?? null,
        ];
    }

    /**
     * @return array{issues: list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>, skipped_file_count: int}
     */
    private function sourceReportIssues(PerimeterData $perimeter): array
    {
        $sources = app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)->get();

        $issues = [];
        $skippedFileCount = 0;

        foreach ($sources as $source) {
            $report = $source->last_sync_report ?? [];

            foreach (is_array($report['issues'] ?? null) ? $report['issues'] : [] as $readerIssue) {
                if (! is_array($readerIssue)) {
                    continue;
                }

                $issues[] = $this->issue(
                    self::CODE_READER_ISSUE,
                    ($readerIssue['severity'] ?? 'error') === 'error' ? 'error' : 'warning',
                    null,
                    (string) ($readerIssue['path'] ?? ''),
                    $source->name.': '.(string) ($readerIssue['message'] ?? $readerIssue['code'] ?? 'Unreadable file.'),
                    'Fix the file so it parses (frontmatter YAML, headings), then sync the source.',
                );
            }

            // One warning per reason, not per file: a source can skip hundreds (#244).
            $skippedPathsByReason = [];
            $skippedFileCount += (int) ($report['skipped_omitted'] ?? 0);

            foreach (is_array($report['skipped'] ?? null) ? $report['skipped'] : [] as $skipped) {
                $path = is_array($skipped) ? (string) ($skipped['path'] ?? '') : (string) $skipped;
                $reason = is_array($skipped) ? (string) ($skipped['reason'] ?? 'skipped') : 'skipped';
                $skippedPathsByReason[$reason][] = $path;
                $skippedFileCount++;
            }

            foreach ($skippedPathsByReason as $reason => $paths) {
                $issues[] = $this->issue(
                    self::CODE_SKIPPED_FILE,
                    'warning',
                    null,
                    $paths[0],
                    $source->name.': '.trans_choice('the sync skipped :count file|the sync skipped :count files', count($paths), ['count' => count($paths)]).' ('.$reason.'), first '.implode(', ', array_slice($paths, 0, 3)).'.',
                    'Move the files inside the brain format, or exclude them on purpose.',
                );
            }
        }

        return ['issues' => $issues, 'skipped_file_count' => $skippedFileCount];
    }

    /**
     * Links to brain files that resolve to no item the reader can open. A hidden target counts as
     * missing, so the check never tells that it exists. External URLs and links to non-markdown
     * files (images, PDFs) are not checked.
     *
     * @param  Collection<int, Item>  $items
     * @return list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function brokenLinks(Collection $items): array
    {
        $itemsById = $items->keyBy('id');

        return array_values($itemsById->keys()->chunk(BrainMapService::ITEM_ID_BATCH_SIZE)
            ->flatMap(static fn (Collection $ids): Collection => ItemLink::query()->whereIn('from_item_id', $ids)->get(['from_item_id', 'to_item_id', 'target'])
                ->filter(static fn (ItemLink $link): bool => ! $itemsById->has($link->to_item_id ?? '') && self::isInternalTarget($link->target)))
            ->map(function (ItemLink $link) use ($itemsById): array {
                /** @var Item $item */
                $item = $itemsById->get($link->from_item_id);

                return $this->issue(
                    self::CODE_BROKEN_LINK,
                    'warning',
                    $item,
                    $item->path,
                    'Link to "'.$link->target.'" points to no entry you can open.',
                    'Correct the link to an existing path, or create the missing entry. An entry outside your access counts as missing.',
                );
            })
            ->all());
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function missingSupersededBy(PerimeterData $perimeter, Collection $items): array
    {
        $superseding = $items->filter(static fn (Item $item): bool => $item->superseded_by !== null);

        if ($superseding->isEmpty()) {
            return [];
        }

        // Under an area limit only the perimeter's own entries count, so the check never tells
        // whether an entry outside it exists (#334).
        $existingKeys = Item::query()
            ->withinPerimeter($perimeter)
            ->whereIn('organisation_id', $superseding->pluck('organisation_id')->unique()->all())
            ->whereIn('stable_key', $superseding->pluck('superseded_by')->unique()->all())
            ->pluck('stable_key')
            ->all();

        return array_values($superseding
            ->reject(static fn (Item $item): bool => in_array($item->superseded_by, $existingKeys, true))
            ->map(fn (Item $item): array => $this->issue(
                self::CODE_MISSING_SUPERSEDED_BY,
                'error',
                $item,
                $item->path,
                'superseded_by "'.$item->superseded_by.'" names no entry.',
                'Set superseded_by to the stable key (path without .md) of the entry that replaces it.',
            ))
            ->all());
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function duplicateResolutionKeys(Collection $items): array
    {
        $active = $items->filter(static fn (Item $item): bool => $item->status === ItemStatusEnum::Active && ($item->resolution_key ?? '') !== '');
        $selectors = $active->map(SectionRetrievalService::declaredProduct(...))->filter()->unique();
        [$uuids, $slugs] = $selectors->partition(static fn (string $selector): bool => Str::isUuid($selector));
        $products = $selectors->isEmpty() ? collect() : Product::query()
            ->join('companies', 'companies.id', '=', 'products.company_id')
            ->whereIn('companies.organisation_id', $active->pluck('organisation_id')->unique())
            ->where(fn ($query) => $query->whereIn('products.id', $uuids)->orWhereIn('products.slug', $slugs))
            ->get(['products.id', 'products.company_id', 'products.slug', 'companies.organisation_id'])
            ->groupBy('organisation_id');

        return array_values($active
            ->groupBy(static function (Item $item) use ($products): string {
                $selector = SectionRetrievalService::declaredProduct($item);
                $productId = $item->product_id;

                if ($selector !== null) {
                    $matches = $products->get($item->organisation_id, collect())->filter(
                        static fn (Product $product): bool => ($item->company_id === null || $product->company_id === $item->company_id)
                            && ($product->slug === $selector || $product->id === $selector),
                    );
                    $productId = $matches->count() === 1 ? $matches->first()?->id : null;
                }

                return implode('|', $productId === null
                    ? [$item->organisation_id, $item->company_id, $selector, $item->resolution_key]
                    : [$item->organisation_id, 'product', $productId, $item->resolution_key]);
            })
            ->filter(static fn (Collection $group): bool => $group->count() > 1)
            ->flatMap(fn (Collection $group): array => $group->map(fn (Item $item): array => $this->issue(
                self::CODE_DUPLICATE_RESOLUTION_KEY,
                'error',
                $item,
                $item->path,
                'Active entries claim resolution key "'.$item->resolution_key.'" in the same scope: '.$group->pluck('path')->implode(', ').'.',
                'Keep one active entry per key: mark the others superseded (superseded_by) or give them their own key.',
            ))->all())
            ->all());
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function overdueReviews(Collection $items): array
    {
        return array_values($items
            ->filter(static fn (Item $item): bool => $item->status === ItemStatusEnum::Active && $item->review_date !== null && $item->review_date->isPast())
            ->map(fn (Item $item): array => $this->issue(
                self::CODE_REVIEW_OVERDUE,
                'warning',
                $item,
                $item->path,
                'Review was due on '.$item->review_date?->toDateString().'.',
                'Review the entry and move review_date forward, or mark it deprecated.',
            ))
            ->all());
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function invalidRejectedOptions(Collection $items): array
    {
        $issues = [];
        foreach ($items as $item) {
            if (! array_key_exists(RejectedOptionData::FIELD, $item->frontmatter ?? [])) {
                continue;
            }

            try {
                RejectedOptionData::listFrom($item->frontmatter[RejectedOptionData::FIELD]);
                $problem = $item->type === 'decision' ? null : 'Only decisions keep rejected options.';
            } catch (InvalidArgumentException $exception) {
                $problem = $exception->getMessage();
            }

            if ($problem !== null) {
                $issues[] = $this->issue(
                    self::CODE_INVALID_REJECTED_OPTIONS,
                    'error',
                    $item,
                    $item->path,
                    $problem.' The decision gives no rejected-option warnings until it is fixed.',
                    'Give each option a key, option and reason within the limits of the format, then sync the source.',
                );
            }
        }

        return $issues;
    }

    private static function isInternalTarget(string $target): bool
    {
        $target = trim($target);

        if ($target === '' || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1) {
            return false;
        }

        $extension = pathinfo((string) parse_url($target, PHP_URL_PATH), PATHINFO_EXTENSION);

        return $extension === '' || strtolower($extension) === 'md';
    }

    /**
     * @return array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}
     */
    private function issue(string $code, string $severity, ?Item $item, string $path, string $message, string $suggestedFix): array
    {
        return [
            'code' => $code,
            'severity' => $severity,
            'item' => $item?->id,
            'stable_key' => $item?->stable_key,
            'path' => $path,
            'message' => $message,
            'suggested_fix' => $suggestedFix,
        ];
    }
}
