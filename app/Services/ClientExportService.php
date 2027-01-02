<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\CompanyKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Exports a client company subtree (case 8): sources, index JSON, manifest.
 */
final class ClientExportService
{
    private const int ASSET_INDEX_LINE_BYTES = 256;

    public function __construct(
        private readonly BrainPerimeterQueryService $perimeters,
        private readonly ClientOffboardingInventoryService $inventory,
        private readonly ClientExportStorageService $exports,
    ) {}

    /**
     * @return array{path: string, request: OffboardingRequest, manifest: array<string, mixed>}
     */
    public function export(Company $company, PerimeterData $perimeter, ?string $destination = null, ?User $causer = null): array
    {
        if ($company->kind !== CompanyKindEnum::Client || ! $this->perimeters->restrict(Company::query(), $perimeter, BrainResourceRegistryService::EXPORT)->whereKey($company->id)->exists()) {
            throw new InvalidArgumentException('Client company is outside the export perimeter.');
        }

        return DB::transaction(function () use ($company, $perimeter, $destination, $causer): array {
            // Sync publishes under this lock, so the inventory and the exported content agree.
            Organisation::query()->lockForUpdate()->findOrFail($company->organisation_id);
            $this->inventory->assertNoPendingSourceMoves($company->organisation_id);

            if ($destination !== null) {
                return $this->exportLocked($company, $perimeter, $destination, $destination, $causer);
            }

            $path = $this->exports->newPath($company);
            $staging = $this->exports->stagingDirectory();
            DB::afterRollBack(fn () => rescue(fn () => $this->exports->deleteManaged($path)));

            try {
                return $this->exportLocked($company, $perimeter, $staging, $path, $causer);
            } finally {
                File::deleteDirectory($staging);
            }
        });
    }

    /** @return array{path: string, request: OffboardingRequest, manifest: array<string, mixed>} */
    private function exportLocked(Company $company, PerimeterData $perimeter, string $root, string $path, ?User $causer): array
    {
        $company->loadMissing('organisation');
        $products = $this->perimeters->restrict(Product::query(), $perimeter, BrainResourceRegistryService::EXPORT)->where('company_id', $company->id);
        $sources = $this->inventory->forClient($this->perimeters->restrict(Source::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company);
        $items = $this->inventory->forClient($this->perimeters->restrict(Item::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company);

        $itemIds = (clone $items)->select('items.id');
        $personalDataRevisions = $this->inventory->protectedRevisions($this->perimeters->restrict(ItemRevision::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company)
            ->whereIn('source_id', (clone $sources)->select('sources.id'));

        $omittedItems = $this->inventory->forClient(Item::query(), $company)->whereNotNull('personal_data_consent_id')->count()
            - (clone $items)->whereNotNull('items.personal_data_consent_id')->count();
        $omittedRevisions = $this->inventory->protectedRevisions(ItemRevision::query(), $company)->count() - $personalDataRevisions->count();
        if ($omittedItems > 0 || $omittedRevisions > 0) {
            throw new InvalidArgumentException(
                'Client export would omit '
                .trans_choice(':count item|:count items', $omittedItems, ['count' => $omittedItems])
                .' and '
                .trans_choice(':count protected revision|:count protected revisions', $omittedRevisions, ['count' => $omittedRevisions])
                .'. Use an organisation owner session with access to the full client scope.',
            );
        }

        $sections = ItemSection::query()->whereIn('item_id', $itemIds);
        $links = ItemLink::query()->whereIn('from_item_id', $itemIds)
            ->where(fn ($links) => $links->whereNull('to_item_id')->orWhereIn('to_item_id', $itemIds));
        $tables = StructuredTable::query()->whereIn('item_id', $itemIds);
        $rows = StructuredRow::query()->whereIn('structured_table_id', (clone $tables)->select('id'));

        File::ensureDirectoryExists($root);

        $manifest = [
            'format' => 'instituta.export.v1',
            'exported_at' => now()->toIso8601String(),
            'organisation' => [
                'id' => $company->organisation_id,
                'slug' => $company->organisation?->slug,
                'name' => $company->organisation?->name,
            ],
            'company' => [
                'id' => $company->id,
                'slug' => $company->slug,
                'name' => $company->name,
                'kind' => $company->kind->value,
            ],
            'products' => $products
                ->select('id', 'slug', 'name', 'inherits_from_parent')->lazyById()
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'slug' => $product->slug,
                    'name' => $product->name,
                    'inherits_from_parent' => $product->inherits_from_parent,
                ]),
            'sources' => $sources->lazyById()->map(fn (Source $source): array => [
                'id' => $source->id,
                'name' => $source->name,
                'provider' => $source->provider->value,
                'last_synced_commit' => $source->last_synced_commit,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
            ]),
            'counts' => [
                'items' => $items->count(),
                'sections' => $sections->count(),
                'links' => $links->count(),
                'tables' => $tables->count(),
                'rows' => $rows->count(),
            ],
        ];

        $index = [
            'items' => $items->lazyById()->map(fn (Item $item): array => [
                'id' => $item->id,
                'organisation_id' => $item->organisation_id,
                'company_id' => $item->company_id,
                'product_id' => $item->product_id,
                'source_id' => $item->source_id,
                'path' => $item->path,
                'stable_key' => $item->stable_key,
                'type' => $item->type,
                'area' => $item->area,
                'title' => $item->title,
                'summary' => $item->summary,
                'visibility' => $item->visibility->value,
                'has_personal_data' => $item->hasPersonalData(),
                'commit' => $item->commit,
                'content_hash' => $item->content_hash,
                'updated_at' => $item->updated_at?->toISOString(),
                'frontmatter' => $item->frontmatter,
                'decision_date' => $item->decision_date?->toDateString(),
                'effective_date' => $item->effective_date?->toDateString(),
                'review_date' => $item->review_date?->toDateString(),
                'resolution_key' => $item->resolution_key,
            ]),
            // Protected history stays reachable for offboarding after a disable and re-sync.
            'personal_data_revisions' => $personalDataRevisions->lazyById()->map(static function (ItemRevision $revision): array {
                $metadata = $revision->metadata;
                unset($metadata['item']['personal_data_consent_id']);

                return ['id' => $revision->id, ...$metadata];
            }),
            'protected_assets' => $this->exportProtectedAssets(
                $root, (clone $items)->whereNotNull('items.personal_data_consent_id')->lazyById(), $personalDataRevisions->lazyById(),
            ),
            'sections' => $sections->lazyById()->map(fn (ItemSection $section): array => $section->only([
                'id', 'item_id', 'organisation_id', 'company_id', 'product_id',
                'anchor', 'heading', 'level', 'position', 'body', 'blocks',
            ])),
            'links' => $links->lazyById()->map(fn (ItemLink $link): array => $link->only([
                'id', 'from_item_id', 'to_item_id', 'organisation_id', 'company_id',
                'product_id', 'target', 'relation',
            ])),
            'tables' => $tables->lazyById()->map(fn (StructuredTable $table): array => $table->only([
                'id', 'item_id', 'organisation_id', 'company_id', 'product_id',
                'table_key', 'columns', 'position',
            ])),
            'rows' => $rows->lazyById()->map(fn (StructuredRow $row): array => $row->only([
                'id', 'structured_table_id', 'item_id', 'organisation_id', 'company_id',
                'product_id', 'values', 'position',
            ])),
        ];

        $writer = app(JsonExportService::class);
        $writer->writeFile($root.'/manifest.json', $manifest);
        $indexPath = $root.'/index.json';
        $writer->writeFile($indexPath, $index);
        $indexHash = hash_file('sha256', $indexPath);
        if ($indexHash === false) {
            throw new RuntimeException('Failed to verify index.json.');
        }

        if ($this->exports->isManaged($path)) {
            $this->exports->upload($root, $path);
        }

        $request = OffboardingRequest::query()->create([
            'company_id' => $company->id,
            'status' => OffboardingStatusEnum::Exported,
            'export_path' => $path,
            'export_index_hash' => $indexHash,
            'requested_at' => now(),
        ]);

        app(ActivityEventLoggerService::class)->exportCompleted($company, $request, $causer);

        return [
            'path' => $path,
            'request' => $request,
            'manifest' => $manifest,
        ];
    }

    /**
     * @param  LazyCollection<int, Item>  $items
     * @param  LazyCollection<int, ItemRevision>  $revisions
     * @return iterable<string, string> Expected SHA-256 digest by export path.
     */
    private function exportProtectedAssets(string $root, LazyCollection $items, LazyCollection $revisions): iterable
    {
        $seen = $this->exports->stagingDirectory();
        $protected = $items->concat($revisions->map(static fn (ItemRevision $revision): Item => (new Item)->newFromBuilder($revision->metadata['item'])));

        try {
            foreach ($protected as $item) {
                $metadata = $item->frontmatter['asset'] ?? null;
                $sha256 = is_array($metadata) ? ($metadata['sha256'] ?? null) : null;
                if (! is_string($sha256)) {
                    continue;
                }

                $path = 'assets/'.$item->source_id.'/'.$sha256;
                $marker = $seen.'/'.hash('sha256', $path);
                if (is_file($marker)) {
                    continue;
                }

                app(BrainAssetStorageService::class)->copyForExport($item->organisation_id, $item->source_id, $sha256, $root.'/'.$path);
                if (! touch($marker)) {
                    throw new RuntimeException('Could not record a protected attachment in the export.');
                }

                yield $path => $sha256;
            }
        } finally {
            File::deleteDirectory($seen);
        }
    }

    /**
     * Packs the index and its protected attachments into a temporary zip for download.
     */
    public function zipExportDirectory(OffboardingRequest $offboarding, string $slug): string
    {
        $exportPath = (string) $offboarding->export_path;

        $zipPath = storage_path('framework/cache/'.$slug.'-export-'.uniqid('', true).'.zip');
        File::ensureDirectoryExists(dirname($zipPath));

        $archive = new ZipArchive;

        if ($archive->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Failed to create export archive.');
        }

        $staging = $this->exports->stagingDirectory();

        try {
            $index = $staging.'/index.json';
            $this->exports->copyTo($exportPath, 'index.json', $index);
            $hash = hash_file('sha256', $index);
            if ($hash === false || $offboarding->export_index_hash === null || ! hash_equals($offboarding->export_index_hash, $hash)) {
                throw new InvalidArgumentException('The export has changed. Create a new client export.');
            }

            $this->exports->copyTo($exportPath, 'manifest.json', $staging.'/manifest.json');
            if (! $archive->addFile($index, 'index.json') || ! $archive->addFile($staging.'/manifest.json', 'manifest.json')) {
                throw new RuntimeException('Failed to include a file in the export archive.');
            }

            foreach ($this->protectedAssetPaths($index) as $fileName => $digest) {
                $destination = $staging.'/'.$fileName;
                $this->exports->copyTo($exportPath, $fileName, $destination);
                if (hash_file('sha256', $destination) !== $digest) {
                    throw new InvalidArgumentException('A protected attachment has changed. Create a complete client export first.');
                }

                if (! $archive->addFile($destination, $fileName)) {
                    throw new RuntimeException('Failed to include a file in the export archive.');
                }
            }

            if (! $archive->close()) {
                throw new RuntimeException('Failed to finish the export archive.');
            }

            return $zipPath;
        } catch (Throwable $exception) {
            unset($archive);
            File::delete($zipPath);

            throw $exception;
        } finally {
            File::deleteDirectory($staging);
        }
    }

    /**
     * Both index writers put top-level fields on four-space lines. The verified index can hold
     * much larger document records, so scan just the asset object with a fixed line buffer.
     *
     * @return iterable<string, string>
     */
    private function protectedAssetPaths(string $index): iterable
    {
        $stream = fopen($index, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not read the client export index.');
        }

        try {
            $isAssetSection = false;
            $isLineStart = true;
            while (($line = fgets($stream, self::ASSET_INDEX_LINE_BYTES)) !== false) {
                $canMatch = $isLineStart;
                $isLineStart = str_ends_with($line, "\n");
                if (! $canMatch || ! $isLineStart) {
                    continue;
                }

                if (! $isAssetSection) {
                    if (preg_match('/^    "protected_assets": (?:\[\]|\{\})[,]?\s*$/', $line) === 1) {
                        return;
                    }

                    $isAssetSection = rtrim($line) === '    "protected_assets": {';

                    continue;
                }

                if (rtrim($line, ",\r\n") === '    }') {
                    return;
                }

                if (preg_match('~^        "(assets/[a-f0-9-]{36}/([a-f0-9]{64}))": "([a-f0-9]{64})",?\s*$~', $line, $asset) !== 1 || $asset[2] !== $asset[3]) {
                    break;
                }

                yield $asset[1] => $asset[3];
            }
        } finally {
            fclose($stream);
        }

        throw new InvalidArgumentException('The export attachment list is unreadable. Create a new client export.');
    }
}
