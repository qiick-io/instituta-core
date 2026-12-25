<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Scanners\SecretPiiScanner;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\SearchIndexWriterService;
use App\Services\SourceSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Removes what earlier syncs indexed from the editor and trash folders that the reader now skips.
 * The next sync drops the live items by itself, but their text would stay readable in the history.
 */
final class PurgeSkippedFolderItemsAction
{
    public function __construct(
        private readonly SearchIndexWriterService $searchIndex = new SearchIndexWriterService,
        private readonly SourceSyncService $sync = new SourceSyncService,
    ) {}

    /**
     * Matches by path, so an item that was restored from the trash keeps its later history.
     *
     * @return Collection<int, array{source_id: string, path: string, is_live: bool, revisions: int}>
     */
    public function matches(): Collection
    {
        $matches = [];

        foreach ([[true, $this->inSkippedFolders(Item::query())], [false, $this->inSkippedFolders(ItemRevision::query())]] as [$isLive, $records]) {
            foreach ($records->get(['source_id', 'path', 'personal_data_consent_id']) as $record) {
                $key = $record->source_id.'|'.$record->path;
                $match = $matches[$key] ?? ['source_id' => $record->source_id, 'path' => $record->path, 'is_live' => false, 'revisions' => 0];
                $matches[$key] = [
                    'source_id' => $match['source_id'],
                    'path' => $record->personal_data_consent_id === null ? $match['path'] : '[sensitive path]',
                    'is_live' => $match['is_live'] || $isLive,
                    'revisions' => $match['revisions'] + (int) ! $isLive,
                ];
            }
        }

        ksort($matches, SORT_STRING);

        return collect(array_values($matches));
    }

    /**
     * @return bool False when a sync holds the source and nothing was removed.
     *
     * @side-effect Deletes index, search and history rows; logs `source.skipped_folders_purged`.
     */
    public function execute(string $sourceId): bool
    {
        $lock = $this->sync->lockFor($sourceId);

        if (! $lock->get()) {
            return false;
        }

        try {
            DB::transaction(function () use ($sourceId): void {
                $source = Source::query()->findOrFail($sourceId);
                // Publication and history pruning take the organisation lock before they touch memberships.
                Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);

                /** @var list<string> $itemIds */
                $itemIds = $this->inSkippedFolders(Item::query(), $sourceId)->pluck('id')->all();
                foreach (array_chunk($itemIds, 500) as $ids) {
                    $this->searchIndex->deleteByItemIds($ids);
                    Item::query()->whereKey($ids)->delete();
                }

                $revisions = $this->inSkippedFolders(ItemRevision::query(), $sourceId)->delete();
                $this->inSkippedFolders(ItemChange::query(), $sourceId)->delete();
                $this->inSkippedFolders(ItemAlias::query(), $sourceId)->delete();
                WithdrawUnsupportedGapDraftsAction::afterRemoval();

                activity('ingest')->performedOn($source)->event('source.skipped_folders_purged')
                    ->withProperties([
                        'organisation_id' => $source->organisation_id,
                        'items_removed' => count($itemIds),
                        'revisions_removed' => $revisions,
                    ])->log('source.skipped_folders_purged');
            }, attempts: 3);
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * People write the paths of the in-app store themselves, so it is left alone.
     *
     * @template TRecord of Model
     *
     * @param  Builder<TRecord>  $records
     * @return Builder<TRecord>
     */
    private function inSkippedFolders(Builder $records, ?string $sourceId = null): Builder
    {
        return $records->useWritePdo()
            ->when($sourceId !== null, static fn (Builder $query) => $query->where('source_id', $sourceId))
            ->whereIn('source_id', Source::query()->select('id')->where('provider', '!=', SourceProviderEnum::Native))
            ->where(static function (Builder $paths): void {
                $folders = [...SecretPiiScanner::TOOL_FOLDERS, ...array_map(static fn (string $prefix): string => $prefix.'%', SecretPiiScanner::TOOL_FOLDER_PREFIXES)];
                foreach ($folders as $folder) {
                    $paths->orWhereRaw('lower(path) like ?', [$folder.'/%'])->orWhereRaw('lower(path) like ?', ['%/'.$folder.'/%']);
                }
            });
    }
}
