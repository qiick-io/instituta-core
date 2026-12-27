<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;
use App\Models\ItemRevision;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Word prefixes of immutable revisions. Pinned search uses them only to skip revisions that
 * cannot match: the caller's authorized revision query still decides what is returned.
 */
final readonly class RevisionSearchIndexService
{
    private const int INDEX_STATUS_ID = 1;

    /** Longer words are stored and probed by their first characters, which only widens the candidates. */
    private const int MAX_TERM_LENGTH = 64;

    private const int BACKFILL_BATCH_SIZE = 100;

    private const int INSERT_BATCH_SIZE = 500;

    public function __construct(private VaultSnapshotService $snapshots) {}

    /** True once every revision has its words, so a pinned search may skip the others. */
    public function isReady(): bool
    {
        return (bool) $this->status()->value('ready');
    }

    public function index(ItemRevision $revision): void
    {
        if (! is_array($revision->metadata['item'] ?? null)) {
            // Snapshot reads cannot hydrate a revision without item metadata, so it has no words to find.
            return;
        }

        // Snapshot hydration reads stored values, which Eloquent syncs only after the created event.
        // The trust level does not affect the words, so the revision is read without the source.
        $item = $this->snapshots->item($revision->newFromBuilder([...$revision->getAttributes(), SourceTrustService::CURRENT_LEVEL_ATTRIBUTE => null]), shouldLoadDetails: false);
        $words = [];
        foreach ($item->sections as $section) {
            foreach ([...SearchQueryData::words($item->title.' '.$section->heading), ...SearchQueryData::words($section->body)] as $word) {
                $words[mb_substr($word, 0, self::MAX_TERM_LENGTH)] = true;
            }
        }

        foreach (array_chunk(array_keys($words), self::INSERT_BATCH_SIZE) as $chunk) {
            DB::table('revision_search_terms')->insertOrIgnore(array_map(
                static fn (int|string $term): array => ['term' => (string) $term, 'item_revision_id' => $revision->id],
                $chunk,
            ));
        }
    }

    /**
     * Revision IDs with a word that starts with one of these query features.
     *
     * @param  list<string>  $terms  Query features from SearchQueryData.
     */
    public function candidates(array $terms): Builder
    {
        $candidates = DB::table('revision_search_terms')->select('item_revision_id');
        $candidates->where(function (Builder $ranges) use ($terms): void {
            foreach (SearchQueryData::wordPrefixes($terms) as $prefix) {
                $prefix = mb_substr($prefix, 0, self::MAX_TERM_LENGTH);
                $upper = self::successor($prefix);
                $ranges->orWhere(fn (Builder $range): Builder => $upper === null
                    ? $range->where('term', '>=', $prefix)
                    : $range->where('term', '>=', $prefix)->where('term', '<', $upper));
            }
        });

        return $candidates;
    }

    /**
     * Resume after the last completed batch. Writes and the observer both skip existing rows,
     * so a revision published during the backfill is never lost or duplicated.
     *
     * @param  (Closure(int): void)|null  $progress
     */
    public function rebuild(?Closure $progress = null): bool
    {
        return $this->withBackfillLock(function () use ($progress): bool {
            $status = $this->status()->first(['ready', 'last_revision_id']);
            if ((bool) ($status->ready ?? false)) {
                return false;
            }

            $revisions = ItemRevision::query()->useWritePdo()->select(['id', 'item_id', 'path', 'metadata', 'native_markdown', 'organisation_id', 'company_id', 'product_id', 'visibility']);
            if (is_string($status?->last_revision_id)) {
                $revisions->where('id', '>', $status->last_revision_id);
            }

            $revisions->chunkById(self::BACKFILL_BATCH_SIZE, function (Collection $batch) use ($progress): void {
                DB::transaction(function () use ($batch): void {
                    // Hold the batch so history pruning cannot delete a revision between read and insert.
                    $locked = ItemRevision::query()->whereKey($batch->modelKeys())->sharedLock()->pluck('id')->flip();
                    foreach ($batch as $revision) {
                        if ($locked->has($revision->id)) {
                            $this->index($revision);
                        }
                    }

                    $this->status()->update(['last_revision_id' => $batch->last()?->getKey()]);
                });

                $progress?->__invoke($batch->count());
            });

            $this->status()->update(['ready' => true, 'last_revision_id' => null]);

            return true;
        });
    }

    /** The smallest string after every string that starts with the prefix, in code point order. */
    private static function successor(string $prefix): ?string
    {
        $codePoints = mb_str_split($prefix);
        while ($codePoints !== []) {
            $last = mb_ord((string) array_pop($codePoints));
            if ($last < 0x10FFFF) {
                $next = $last + 1 === 0xD800 ? 0xE000 : $last + 1;

                return implode('', $codePoints).mb_chr($next);
            }
        }

        return null;
    }

    private function status(): Builder
    {
        return DB::table('revision_search_index_status')->useWritePdo()->where('id', self::INDEX_STATUS_ID);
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

        $name = hash('sha256', 'instituta:revision-search:'.$connection->getDatabaseName());
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name], false);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('The revision search index is already being rebuilt.');
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }
}
