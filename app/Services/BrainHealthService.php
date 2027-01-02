<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Product;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The brain's health (#231): what the last syncs left wrong, read from the index they wrote, so
 * it always matches the latest sync. Reader issues and skipped files come from each source's
 * last sync report; broken internal links, `superseded_by` pointing nowhere, several active
 * entries claiming one resolution key in the same scope, and overdue reviews from the index.
 * Every issue names its item and path and suggests a fix.
 */
final class BrainHealthService
{
    public const int ISSUE_LIMIT = 50;

    private const int SKIPPED_EXAMPLES = 3;

    public const string CODE_READER_ISSUE = 'reader_issue';

    public const string CODE_SKIPPED_FILE = 'skipped_file';

    public const string CODE_BROKEN_LINK = 'broken_link';

    public const string CODE_MISSING_SUPERSEDED_BY = 'missing_superseded_by';

    public const string CODE_DUPLICATE_RESOLUTION_KEY = 'duplicate_resolution_key';

    public const string CODE_REVIEW_OVERDUE = 'review_overdue';

    /**
     * @return array{issues: list<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>, counts: array<string, int>, error_count: int, warning_count: int, skipped_file_count: int|null, issues_shown?: int, issues_total?: int}
     */
    public function check(PerimeterData $perimeter, int $limit = self::ISSUE_LIMIT, int $offset = 0): array
    {
        $items = Item::query()->withinPerimeter($perimeter, shouldMaterializeKeys: DB::getDriverName() === 'pgsql');
        $canReadReports = app(BrainPerimeterQueryService::class)->allowsUnrestrictedScope(
            $perimeter, BrainResourceRegistryService::READ,
        );

        $skipped = 0;
        $sources = $canReadReports ? $this->sourceReportIssues($perimeter, $skipped) : [];
        $issues = [];
        $counts = [];
        $severities = ['error' => 0, 'warning' => 0];
        $total = 0;
        foreach ([$sources, $this->brokenLinks($items), $this->missingSupersededBy($items), $this->duplicateResolutionKeys($items), $this->overdueReviews($items)] as $diagnostics) {
            foreach ($diagnostics as $issue) {
                if ($total >= $offset && count($issues) < min($limit, self::ISSUE_LIMIT)) {
                    $issues[] = $issue;
                }

                $total++;
                $counts[$issue['code']] = ($counts[$issue['code']] ?? 0) + 1;
                $severities[$issue['severity']]++;
            }
        }

        return [
            'issues' => $issues,
            'counts' => $counts,
            'error_count' => $severities['error'],
            'warning_count' => $severities['warning'],
            'skipped_file_count' => $canReadReports ? $skipped : null,
            ...($canReadReports ? ['issues_shown' => count($issues), 'issues_total' => $total] : []),
        ];
    }

    /**
     * Sync reports cover whole sources, so they are read only for unrestricted perimeters.
     *
     * @return iterable<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function sourceReportIssues(PerimeterData $perimeter, int &$skippedCount): iterable
    {
        $sources = app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)
            ->select('sources.id', 'sources.name', 'sources.last_sync_report')->lazyById();

        foreach ($sources as $source) {
            $report = $source->last_sync_report ?? [];

            foreach (is_array($report['issues'] ?? null) ? $report['issues'] : [] as $readerIssue) {
                if (! is_array($readerIssue)) {
                    continue;
                }

                yield $this->issue(
                    self::CODE_READER_ISSUE,
                    ($readerIssue['severity'] ?? 'error') === 'error' ? 'error' : 'warning',
                    null,
                    (string) ($readerIssue['path'] ?? ''),
                    $source->name.': '.(string) ($readerIssue['message'] ?? $readerIssue['code'] ?? 'Unreadable file.'),
                    'Fix the file so it parses (frontmatter YAML, headings), then sync the source.',
                );
            }

            // One warning per reason, with only the first few examples.
            $reasons = [];
            $skippedCount += (int) ($report['skipped_omitted'] ?? 0);
            foreach (is_array($report['skipped'] ?? null) ? $report['skipped'] : [] as $skipped) {
                $path = is_array($skipped) ? (string) ($skipped['path'] ?? '') : (string) $skipped;
                $reason = is_array($skipped) ? (string) ($skipped['reason'] ?? 'skipped') : 'skipped';
                $reasons[$reason] ??= ['count' => 0, 'paths' => []];
                $reasons[$reason]['count']++;
                $skippedCount++;
                if (count($reasons[$reason]['paths']) < self::SKIPPED_EXAMPLES) {
                    $reasons[$reason]['paths'][] = $path;
                }
            }

            foreach ($reasons as $reason => ['count' => $count, 'paths' => $paths]) {
                yield $this->issue(
                    self::CODE_SKIPPED_FILE,
                    'warning',
                    null,
                    $paths[0],
                    $source->name.': '.trans_choice('the sync skipped :count file|the sync skipped :count files', $count, ['count' => $count]).' ('.$reason.'), first '.implode(', ', $paths).'.',
                    'Move the files inside the brain format, or exclude them on purpose.',
                );
            }
        }
    }

    /**
     * A hidden target counts as missing. Only brain Markdown links are checked.
     *
     * @param  Builder<Item>  $items
     * @return iterable<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function brokenLinks(Builder $items): iterable
    {
        $links = ItemLink::query()->joinSub((clone $items)->select('items.id', 'items.path', 'items.stable_key'), 'origins', 'origins.id', '=', 'item_links.from_item_id')
            ->where(fn ($query) => $query->whereNull('item_links.to_item_id')->orWhereNotIn('item_links.to_item_id', (clone $items)->select('items.id')))
            ->select('item_links.id', 'item_links.target', 'origins.id as origin_id', 'origins.path', 'origins.stable_key')
            ->toBase()->lazyById(column: 'item_links.id', alias: 'id');

        foreach ($links as $link) {
            if (self::isInternalTarget($link->target)) {
                $item = (new Item)->newFromBuilder(['id' => $link->origin_id, 'stable_key' => $link->stable_key]);

                yield $this->issue(
                    self::CODE_BROKEN_LINK, 'warning', $item, $link->path,
                    'Link to "'.$link->target.'" points to no entry you can open.',
                    'Correct the link to an existing path, or create the missing entry. An entry outside your access counts as missing.',
                );
            }
        }
    }

    /**
     * @param  Builder<Item>  $items
     * @return iterable<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function missingSupersededBy(Builder $items): iterable
    {
        $target = DB::query()->fromSub((clone $items)->select('items.organisation_id', 'items.stable_key'), 'replacements')
            ->whereColumn('replacements.organisation_id', 'items.organisation_id')
            ->whereColumn('replacements.stable_key', 'items.superseded_by');
        $missing = (clone $items)->whereNotNull('items.superseded_by')->whereNotExists($target)
            ->select('items.id', 'items.path', 'items.stable_key', 'items.superseded_by')->lazyById();

        foreach ($missing as $item) {
            yield $this->issue(
                self::CODE_MISSING_SUPERSEDED_BY, 'error', $item, $item->path,
                'superseded_by "'.$item->superseded_by.'" names no entry.',
                'Set superseded_by to the stable key (path without .md) of the entry that replaces it.',
            );
        }
    }

    /**
     * A unique product selector and a product-owned source resolve into the same group.
     * Unknown or ambiguous selectors stay distinct from the normal scope of the source.
     *
     * @param  Builder<Item>  $items
     * @return iterable<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function duplicateResolutionKeys(Builder $items): iterable
    {
        $driver = DB::connection()->getDriverName();
        $selector = match ($driver) {
            'pgsql' => "case when jsonb_typeof(items.frontmatter::jsonb->'product') = 'string' then items.frontmatter->>'product' end",
            'mysql', 'mariadb' => "case when json_type(json_extract(items.frontmatter, '$.product')) = 'STRING' then binary json_unquote(json_extract(items.frontmatter, '$.product')) end",
            default => "case when json_type(items.frontmatter, '$.product') = 'text' then json_extract(items.frontmatter, '$.product') end",
        };
        $productIdText = match ($driver) {
            'pgsql' => 'cast(products.id as text)',
            'mysql', 'mariadb' => 'binary products.id',
            default => 'products.id',
        };
        $productSlug = in_array($driver, ['mysql', 'mariadb'], true) ? 'binary products.slug' : 'products.slug';
        $key = in_array($driver, ['mysql', 'mariadb'], true) ? 'binary resolution_key' : 'resolution_key';
        $active = (clone $items)->where('items.status', ItemStatusEnum::Active->value)->where('items.resolution_key', '<>', '')
            ->select('items.id', 'items.organisation_id', 'items.company_id', 'items.product_id', 'items.stable_key', 'items.path', 'items.resolution_key')
            ->selectRaw("nullif(nullif($selector, ''), 'fleet') as selector");
        $matchingProducts = Product::query()->join('companies', 'companies.id', '=', 'products.company_id')
            ->whereColumn('companies.organisation_id', 'claims.organisation_id')
            ->where(fn ($company) => $company->whereNull('claims.company_id')->orWhereColumn('products.company_id', 'claims.company_id'))
            ->whereRaw("($productIdText = claims.selector or $productSlug = claims.selector)");
        $resolved = DB::query()->fromSub($active, 'claims')->select('claims.*')
            ->selectSub((clone $matchingProducts)->selectRaw("case when count(*) = 1 then min($productIdText) end"), 'selected_product');
        $scope = 'case when selector is null then product_id else selected_product end';
        if ($driver === 'pgsql') {
            $scope = 'case when selector is null then cast(product_id as text) else selected_product end';
        }

        $groups = DB::query()->fromSub($resolved, 'resolved_claims')->select('id', 'stable_key', 'path', 'resolution_key')
            ->selectRaw("count(*) over (partition by organisation_id, $key, $scope, case when ($scope) is null then company_id end, case when ($scope) is null then selector end) as claims_count");
        $duplicates = DB::query()->fromSub($groups, 'duplicate_claims')->where('claims_count', '>', 1)->lazyById();

        foreach ($duplicates as $duplicate) {
            $item = (new Item)->newFromBuilder(['id' => $duplicate->id, 'stable_key' => $duplicate->stable_key]);

            yield $this->issue(
                self::CODE_DUPLICATE_RESOLUTION_KEY, 'error', $item, $duplicate->path,
                'Active entries claim resolution key "'.$duplicate->resolution_key.'" in the same scope.',
                'Keep one active entry per key: mark the others superseded (superseded_by) or give them their own key.',
            );
        }
    }

    /**
     * @param  Builder<Item>  $items
     * @return iterable<array{code: string, severity: string, item: string|null, stable_key: string|null, path: string, message: string, suggested_fix: string}>
     */
    private function overdueReviews(Builder $items): iterable
    {
        $overdue = (clone $items)->where('items.status', ItemStatusEnum::Active->value)->where('items.review_date', '<', now())
            ->select('items.id', 'items.path', 'items.stable_key', 'items.review_date')->lazyById();

        foreach ($overdue as $item) {
            yield $this->issue(
                self::CODE_REVIEW_OVERDUE, 'warning', $item, $item->path,
                'Review was due on '.$item->review_date?->toDateString().'.',
                'Review the entry and move review_date forward, or mark it deprecated.',
            );
        }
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
