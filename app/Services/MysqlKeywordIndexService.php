<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Item;
use App\Models\ItemSection;
use App\Services\Authorization\BrainAuthorizationMemoService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Maintains the narrow MySQL candidate index and per-item document counts. */
final class MysqlKeywordIndexService
{
    private const int INDEX_STATUS_ID = 1;

    /** Bump when a schema or lexer change requires rewriting existing projection rows. */
    private const int PROJECTION_VERSION = 1;

    private const int BACKFILL_BATCH_SIZE = 100;

    private const int SECTION_BATCH_SIZE = 20;

    private const int SECTION_BATCH_BYTES = 512 * 1024;

    private ?bool $isInstalled = null;

    /** @var array<string, bool> Items being replaced, indexed once after their last write. */
    private array $batchedItems = [];

    public function isInstalled(): bool
    {
        return $this->isInstalled ??= DB::getDriverName() === 'mysql' && Schema::hasTable('mysql_keyword_index_status');
    }

    public function isReady(): bool
    {
        return $this->isInstalled() && $this->status()
            ->where('ready', true)->where('schema_version', self::PROJECTION_VERSION)->exists();
    }

    /** One request asks this at every step of a read, so the status is read once until something is written. */
    public function canSearchLive(): bool
    {
        return DB::transactionLevel() <= 1
            && BrainAuthorizationMemoService::remember(['mysql-keyword-index-ready'], fn (): bool => $this->isReady());
    }

    /**
     * Resume the current version after its last completed batch. A completed projection
     * stays online during upgrades that use the same schema and lexer.
     *
     * @param  (Closure(int): void)|null  $progress
     */
    public function rebuild(?Closure $progress = null): bool
    {
        return $this->withBackfillLock(function () use ($progress): bool {
            $status = $this->status()->first(['ready', 'schema_version', 'last_item_id']);
            $isCurrentVersion = (int) ($status->schema_version ?? 0) === self::PROJECTION_VERSION;
            if ($isCurrentVersion && ($status->ready ?? false)) {
                return false;
            }

            $checkpoint = $isCurrentVersion ? $status?->last_item_id : null;
            DB::table('mysql_keyword_index_status')->upsert([[
                'id' => self::INDEX_STATUS_ID,
                'ready' => false,
                'schema_version' => self::PROJECTION_VERSION,
                'last_item_id' => $checkpoint,
            ]], ['id'], ['ready', 'schema_version', 'last_item_id']);

            $items = Item::query()->useWritePdo()->select('id');
            if (is_string($checkpoint)) {
                $items->where('id', '>', $checkpoint);
            }

            $items->chunkById(self::BACKFILL_BATCH_SIZE, function (Collection $items) use ($progress): void {
                foreach ($items as $item) {
                    $this->refreshItem($item->id);
                }

                $last = $items->last();
                if ($last !== null) {
                    $this->status()->update(['last_item_id' => $last->id]);
                }

                $progress?->__invoke($items->count());
            });

            $this->status()->update(['ready' => true, 'last_item_id' => null]);

            return true;
        });
    }

    /** Discard the checkpoint before returning to code that does not maintain the projection. */
    public function invalidate(): void
    {
        $this->withBackfillLock(fn () => $this->status()->update(['ready' => false, 'last_item_id' => null]));
    }

    private function status(): Builder
    {
        return DB::table('mysql_keyword_index_status')->useWritePdo()->where('id', self::INDEX_STATUS_ID);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function withBackfillLock(Closure $work): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            return $work();
        }

        $name = hash('sha256', 'instituta:mysql-keywords:'.$connection->getDatabaseName());
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name], false);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('The MySQL keyword index is already being rebuilt or invalidated.');
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }

    /**
     * Rebuild the projection once after the replacement succeeds. Use the caller's item
     * transaction or open one so the primary sections and projection commit together.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public function batchSections(string $itemId, Closure $write): mixed
    {
        if (isset($this->batchedItems[$itemId])) {
            return $write();
        }

        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn () => $this->batchSections($itemId, $write));
        }

        $this->batchedItems[$itemId] = false;
        try {
            $result = $write();
            if ($this->batchedItems[$itemId]) {
                $this->refreshItem($itemId);
            }

            return $result;
        } finally {
            unset($this->batchedItems[$itemId]);
        }
    }

    public function refreshItem(string $itemId): void
    {
        DB::transaction(function () use ($itemId): void {
            $item = Item::query()->lockForUpdate()->find($itemId, ['id', 'organisation_id', 'title']);
            if ($item === null) {
                return;
            }

            $counts = [];
            $documents = 0;
            $item->sections()->select(['id', 'item_id', 'heading', 'body', 'token_estimate'])
                ->chunkById(self::SECTION_BATCH_SIZE, function (Collection $sections) use ($item, &$counts, &$documents): void {
                    $rows = [];
                    $bytes = 0;
                    foreach ($sections as $section) {
                        $row = $this->row($section, $item);
                        $rowBytes = strlen($row['words']);
                        if ($rows !== [] && $bytes + $rowBytes > self::SECTION_BATCH_BYTES) {
                            DB::table('mysql_keyword_sections')->upsert($rows, ['section_id'], ['words', 'tokens']);
                            $rows = [];
                            $bytes = 0;
                        }

                        $rows[] = $row;
                        $bytes += $rowBytes;
                        $this->adjust($counts, MysqlKeywordLexemesService::prefixes($row['words']), 1);
                        $documents++;
                    }

                    DB::table('mysql_keyword_sections')->upsert($rows, ['section_id'], ['words', 'tokens']);
                });
            $this->writeFrequencies($itemId, $counts, $documents);
        });
    }

    public function upsertSection(ItemSection $section): void
    {
        if (isset($this->batchedItems[$section->item_id])) {
            $this->batchedItems[$section->item_id] = $this->batchedItems[$section->item_id]
                || $section->wasRecentlyCreated || $section->wasChanged(['heading', 'body', 'token_estimate']);

            return;
        }

        DB::transaction(function () use ($section): void {
            $item = Item::query()->lockForUpdate()->find($section->item_id, ['id', 'organisation_id', 'title']);
            if ($item === null) {
                return;
            }

            $row = $this->row($section, $item);
            $previous = DB::table('mysql_keyword_sections')->useWritePdo()->where('section_id', $section->id)->first(['words', 'tokens']);
            if ($previous !== null && $previous->words === $row['words'] && (int) $previous->tokens === $row['tokens']) {
                return;
            }

            DB::table('mysql_keyword_sections')->upsert([$row], ['section_id'], ['words', 'tokens']);
            $statistics = DB::table('mysql_keyword_item_frequencies')->useWritePdo()->where('item_id', $item->id)->first(['documents', 'frequencies']);
            if ($statistics === null) {
                $this->refreshStatistics($item->id);

                return;
            }

            $counts = $this->decode($statistics->frequencies);
            if ($previous !== null) {
                $this->adjust($counts, MysqlKeywordLexemesService::prefixes((string) $previous->words), -1);
            }

            $this->adjust($counts, MysqlKeywordLexemesService::prefixes($row['words']), 1);
            $this->writeFrequencies($item->id, $counts, (int) $statistics->documents + (int) ($previous === null));
        });
    }

    /** Recount the compact projection after section deletions, including bulk deletes. */
    public function refreshStatistics(string $itemId): void
    {
        if (isset($this->batchedItems[$itemId])) {
            $this->batchedItems[$itemId] = true;

            return;
        }

        DB::transaction(function () use ($itemId): void {
            if (! Item::query()->lockForUpdate()->find($itemId, ['id'])) {
                return;
            }

            $counts = [];
            $documents = 0;
            $sections = DB::table('mysql_keyword_sections')->useWritePdo()->where('item_id', $itemId)
                ->select('section_id', 'words')->lazyById(self::SECTION_BATCH_SIZE, 'section_id');
            foreach ($sections as $section) {
                $this->adjust($counts, MysqlKeywordLexemesService::prefixes((string) $section->words), 1);
                $documents++;
            }

            $this->writeFrequencies($itemId, $counts, $documents);
        });
    }

    /** @param list<string> $itemIds */
    public function deleteByItemIds(array $itemIds): void
    {
        DB::table('mysql_keyword_sections')->whereIn('item_id', $itemIds)->delete();
        DB::table('mysql_keyword_item_frequencies')->whereIn('item_id', $itemIds)->delete();
    }

    /** @return array{section_id: string, item_id: string, words: string, tokens: int} */
    private function row(ItemSection $section, Item $item): array
    {
        $tokens = $section->token_estimate ?? 0;

        return [
            'section_id' => $section->id,
            'item_id' => $item->id,
            'tokens' => $tokens,
            'words' => MysqlKeywordLexemesService::document($item->organisation_id, $tokens, $item->title, $section->heading, $section->body),
        ];
    }

    /** @param array<string, int> $counts
     * @param  array<string, true>  $prefixes
     */
    private function adjust(array &$counts, array $prefixes, int $delta): void
    {
        foreach ($prefixes as $prefix => $_isPresent) {
            $count = ($counts[$prefix] ?? 0) + $delta;
            if ($count <= 0) {
                unset($counts[$prefix]);
            } else {
                $counts[$prefix] = $count;
            }
        }
    }

    /** @param array<string, int> $frequencies */
    private function writeFrequencies(string $itemId, array $frequencies, int $documents): void
    {
        DB::table('mysql_keyword_item_frequencies')->upsert([[
            'item_id' => $itemId,
            'documents' => $documents,
            'frequencies' => json_encode((object) $frequencies, JSON_THROW_ON_ERROR),
        ]], ['item_id'], ['documents', 'frequencies']);
    }

    /** @return array<string, int> */
    private function decode(mixed $frequencies): array
    {
        /** @var array<string, int> $counts */
        $counts = json_decode((string) $frequencies, true, flags: JSON_THROW_ON_ERROR);

        return $counts;
    }
}
