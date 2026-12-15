<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\OffboardingRequest;
use App\Models\Product;
use App\Models\Source;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use JsonException;

/** Identifies the client records covered by export before any offboarding data can be removed. */
final class ClientOffboardingInventoryService
{
    /** Called under the organisation lock before an inventory is exported or erased. */
    public function assertNoPendingSourceMoves(string $organisationId): void
    {
        if (Source::query()->useWritePdo()->where('organisation_id', $organisationId)->whereNotNull('scope_rewrite_id')->exists()) {
            throw new InvalidArgumentException('A source is being moved in this organisation. Retry after the move completes.');
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records
     * @return Builder<TModel>
     */
    public function forClient(Builder $records, Company $company): Builder
    {
        return $records->useWritePdo()->where('organisation_id', $company->organisation_id)
            ->where(fn (Builder $scope) => $scope->where('company_id', $company->id)
                ->orWhereIn('product_id', Product::query()->where('company_id', $company->id)->select('id')));
    }

    /**
     * @param  Builder<ItemRevision>  $revisions
     * @return Builder<ItemRevision>
     */
    public function protectedRevisions(Builder $revisions, Company $company): Builder
    {
        return $revisions->useWritePdo()->whereNotNull('personal_data_consent_id')
            ->whereIn('source_id', $this->forClient(Source::query(), $company)->select('id'));
    }

    /**
     * An offboarding entry identifies one exported index. Missing, replaced and older indexes
     * require a new export before the client records can be erased.
     *
     * @param  Collection<int, Item>  $items
     */
    public function assertExportCovers(OffboardingRequest $request, Company $company, Collection $items): void
    {
        $index = $this->readExportIndex($request);
        $this->verifiedAssetPaths((string) $request->export_path, $index['protected_assets']);
        $exportedItems = collect($index['items'])->keyBy('id');
        $exportedRevisionIds = array_column($index['personal_data_revisions'], 'id');
        $hasUnexportedItems = $items->contains(function (Item $item) use ($exportedItems): bool {
            $previous = $exportedItems->get($item->id);

            return $previous === null || $previous['content_hash'] !== $item->content_hash
                || $previous['updated_at'] !== $item->updated_at?->toISOString();
        });

        if ($hasUnexportedItems || $this->protectedRevisions(ItemRevision::query(), $company)->whereNotIn('id', $exportedRevisionIds)->exists()) {
            throw new InvalidArgumentException('The preceding export omits items or protected revisions that would be erased. Create a complete client export first.');
        }
    }

    /**
     * @return array{items: list<array{id: string, content_hash: string, updated_at: string|null}>, personal_data_revisions: list<array{id: string}>, protected_assets: array<string, string>}
     */
    public function readExportIndex(OffboardingRequest $request): array
    {
        $path = $request->export_path === null ? null : $request->export_path.'/index.json';

        if ($path === null || $request->export_index_hash === null || ! File::isFile($path)) {
            throw new InvalidArgumentException('The export cannot be verified. Create a new client export.');
        }

        $contents = File::get($path);
        if (! hash_equals($request->export_index_hash, hash('sha256', $contents))) {
            throw new InvalidArgumentException('The export has changed. Create a new client export.');
        }

        try {
            return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The export is unreadable. Create a new client export.', previous: $exception);
        }
    }

    /**
     * @param  array<string, string>  $assets
     * @return list<string>
     */
    public function verifiedAssetPaths(string $root, array $assets): array
    {
        foreach ($assets as $path => $digest) {
            if (preg_match('~\Aassets/[a-f0-9-]{36}/([a-f0-9]{64})\z~', (string) $path, $parts) !== 1
                || $parts[1] !== $digest || ! File::isFile($root.'/'.$path)
                || hash_file('sha256', $root.'/'.$path) !== $digest) {
                throw new InvalidArgumentException('A protected attachment is missing or changed in the export. Create a complete client export first.');
            }
        }

        return array_keys($assets);
    }
}
