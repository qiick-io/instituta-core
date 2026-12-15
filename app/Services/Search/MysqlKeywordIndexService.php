<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\Item;
use App\Models\ItemSection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Maintains the narrow MySQL candidate index and per-item document counts. */
final class MysqlKeywordIndexService
{
    private const int INDEX_STATUS_ID = 1;

    private const int BACKFILL_BATCH_SIZE = 100;

    public function isInstalled(): bool
    {
        return DB::getDriverName() === 'mysql' && Schema::hasTable('mysql_keyword_index_status');
    }

    public function isReady(): bool
    {
        return $this->isInstalled() && DB::table('mysql_keyword_index_status')->useWritePdo()->where('id', self::INDEX_STATUS_ID)->exists();
    }

    public function canSearchLive(): bool
    {
        return DB::transactionLevel() <= 1 && $this->isReady();
    }

    /** Backfill full item groups under their existing write lock before enabling reads. */
    public function rebuild(): void
    {
        Item::query()->useWritePdo()->select('id')->chunkById(self::BACKFILL_BATCH_SIZE, function (Collection $items): void {
            foreach ($items as $item) {
                $this->refreshItem($item->id);
            }
        });

        DB::table('mysql_keyword_index_status')->insertOrIgnore(['id' => self::INDEX_STATUS_ID]);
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
                ->chunkById(self::BACKFILL_BATCH_SIZE, function (Collection $sections) use ($item, &$counts, &$documents): void {
                    $rows = [];
                    foreach ($sections as $section) {
                        $row = $this->row($section, $item);
                        $rows[] = $row;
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
        DB::transaction(function () use ($itemId): void {
            if (! Item::query()->lockForUpdate()->find($itemId, ['id'])) {
                return;
            }

            $counts = [];
            $documents = 0;
            foreach (DB::table('mysql_keyword_sections')->useWritePdo()->where('item_id', $itemId)->select('words')->cursor() as $section) {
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
