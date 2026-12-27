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
use App\Models\RejectedOption;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Exports a client company subtree (case 8): sources, index JSON, manifest.
 */
final class ClientExportService
{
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
        $sources = $this->inventory->forClient($this->perimeters->restrict(Source::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company)
            ->orderBy('name')->get();
        $items = $this->inventory->forClient($this->perimeters->restrict(Item::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company)
            ->orderBy('path')->get();

        $itemIds = $items->pluck('id')->all();
        $personalDataRevisions = $this->inventory->protectedRevisions($this->perimeters->restrict(ItemRevision::query(), $perimeter, BrainResourceRegistryService::EXPORT), $company)
            ->whereIn('source_id', $sources->pluck('id')->all())
            ->orderBy('created_at')->orderBy('id')->get();

        $omittedItems = $this->inventory->forClient(Item::query(), $company)->whereNotNull('personal_data_consent_id')->count()
            - $items->filter(static fn (Item $item): bool => $item->hasPersonalData())->count();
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

        $sections = $itemIds === []
            ? collect()
            : ItemSection::query()->whereIn('item_id', $itemIds)->orderBy('position')->get();
        $links = $itemIds === []
            ? collect()
            : ItemLink::query()->whereIn('from_item_id', $itemIds)
                ->where(fn ($links) => $links->whereNull('to_item_id')->orWhereIn('to_item_id', $itemIds))->orderBy('target')->get();
        $tables = $itemIds === []
            ? collect()
            : StructuredTable::query()->whereIn('item_id', $itemIds)->orderBy('position')->get();
        $tableIds = $tables->pluck('id')->all();
        $rows = $tableIds === []
            ? collect()
            : StructuredRow::query()->whereIn('structured_table_id', $tableIds)->orderBy('position')->get();

        $rejectedOptions = $itemIds === []
            ? collect()
            : RejectedOption::query()->whereIn('item_id', $itemIds)->orderBy('item_id')->orderBy('option_key')->get();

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
                ->orderBy('slug')
                ->get(['id', 'slug', 'name', 'inherits_from_parent'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'slug' => $product->slug,
                    'name' => $product->name,
                    'inherits_from_parent' => $product->inherits_from_parent,
                ])
                ->values()
                ->all(),
            'sources' => $sources->map(fn (Source $source): array => [
                'id' => $source->id,
                'name' => $source->name,
                'provider' => $source->provider->value,
                'last_synced_commit' => $source->last_synced_commit,
                'company_id' => $source->company_id,
                'product_id' => $source->product_id,
            ])->values()->all(),
            'counts' => [
                'items' => $items->count(),
                'sections' => $sections->count(),
                'links' => $links->count(),
                'tables' => $tables->count(),
                'rows' => $rows->count(),
            ],
        ];

        $index = [
            'items' => $items->map(fn (Item $item): array => [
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
            ])->values()->all(),
            // Protected history stays reachable for offboarding after a disable and re-sync.
            'personal_data_revisions' => $personalDataRevisions->map(static function (ItemRevision $revision): array {
                $metadata = $revision->metadata;
                unset($metadata['item']['personal_data_consent_id']);

                return ['id' => $revision->id, ...$metadata];
            })->values()->all(),
            'protected_assets' => $this->exportProtectedAssets($root, $items, $personalDataRevisions),
            'sections' => $sections->map(fn (ItemSection $section): array => $section->only([
                'id', 'item_id', 'organisation_id', 'company_id', 'product_id',
                'anchor', 'heading', 'level', 'position', 'body', 'blocks',
            ]))->values()->all(),
            'links' => $links->map(fn (ItemLink $link): array => $link->only([
                'id', 'from_item_id', 'to_item_id', 'organisation_id', 'company_id',
                'product_id', 'target', 'relation',
            ]))->values()->all(),
            'tables' => $tables->map(fn (StructuredTable $table): array => $table->only([
                'id', 'item_id', 'organisation_id', 'company_id', 'product_id',
                'table_key', 'columns', 'position',
            ]))->values()->all(),
            'rows' => $rows->map(fn (StructuredRow $row): array => $row->only([
                'id', 'structured_table_id', 'item_id', 'organisation_id', 'company_id',
                'product_id', 'values', 'position',
            ]))->values()->all(),
            'rejected_options' => $rejectedOptions->map(fn (RejectedOption $option): array => $option->only([
                'id', 'item_id', 'source_id', 'organisation_id', 'company_id', 'product_id',
                'option_key', 'option', 'reason', 'reconsider_when', 'aliases', 'reopened_by',
            ]))->values()->all(),
        ];

        $manifestPath = $root.'/manifest.json';
        $indexPath = $root.'/index.json';

        if (File::put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n") === false) {
            throw new RuntimeException('Failed to write manifest.json');
        }
        $indexContents = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (File::put($indexPath, $indexContents) !== strlen($indexContents)) {
            throw new RuntimeException('Failed to write index.json');
        }

        if ($this->exports->isManaged($path)) {
            $this->exports->upload($root, $path);
        }

        $request = OffboardingRequest::query()->create([
            'company_id' => $company->id,
            'status' => OffboardingStatusEnum::Exported,
            'export_path' => $path,
            'export_index_hash' => hash('sha256', $indexContents),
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
     * @param  Collection<int, Item>  $items
     * @param  Collection<int, ItemRevision>  $revisions
     * @return array<string, string> Expected SHA-256 digest by export path.
     */
    private function exportProtectedAssets(string $root, Collection $items, Collection $revisions): array
    {
        $assets = [];
        $protected = $items->filter(static fn (Item $item): bool => $item->hasPersonalData())
            ->concat($revisions->map(static fn (ItemRevision $revision): Item => (new Item)->newFromBuilder($revision->metadata['item'])));

        foreach ($protected as $item) {
            $metadata = $item->frontmatter['asset'] ?? null;
            $sha256 = is_array($metadata) ? ($metadata['sha256'] ?? null) : null;
            if (! is_string($sha256)) {
                continue;
            }

            $path = 'assets/'.$item->source_id.'/'.$sha256;
            if (! isset($assets[$path])) {
                app(BrainAssetStorageService::class)->copyForExport($item->organisation_id, $item->source_id, $sha256, $root.'/'.$path);
                $assets[$path] = $sha256;
            }
        }

        return $assets;
    }

    /**
     * Packs the index and its protected attachments into a temporary zip for download.
     */
    public function zipExportDirectory(OffboardingRequest $offboarding, string $slug): string
    {
        $index = $this->inventory->readExportIndex($offboarding);
        $exportPath = (string) $offboarding->export_path;
        $assets = $this->inventory->verifiedAssetPaths($exportPath, $index['protected_assets']);

        $zipPath = storage_path('framework/cache/'.$slug.'-export-'.uniqid('', true).'.zip');
        File::ensureDirectoryExists(dirname($zipPath));

        $archive = new ZipArchive;

        if ($archive->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Failed to create export archive.');
        }

        $staging = $this->exports->stagingDirectory();

        try {
            foreach (['manifest.json', 'index.json', ...$assets] as $fileName) {
                $destination = $staging.'/'.$fileName;
                $this->exports->copyTo($exportPath, $fileName, $destination);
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
}
