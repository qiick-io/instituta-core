<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;
use App\Models\ItemRevision;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Word prefixes of immutable revisions. Pinned search uses them only to skip revisions that
 * cannot match: the caller's authorized revision query still decides what is returned. A
 * revision without a completeness mark is always scanned, so a missing or partial entry only
 * costs time.
 */
final readonly class RevisionSearchIndexService
{
    use DetectsConcurrencyErrors;

    /** Longer words are stored and probed by their first characters, which only widens the candidates. */
    private const int MAX_TERM_LENGTH = 64;

    private const int BACKFILL_BATCH_SIZE = 100;

    private const int INSERT_BATCH_SIZE = 500;

    private const int PRESSURE_PAUSE_SECONDS = 5;

    public function __construct(private VaultSnapshotService $snapshots, private SourceWritePressureService $pressure) {}

    /**
     * Write the words and then the mark in one short transaction. Inside a publication it runs
     * in a savepoint, so a failure leaves the revision unmarked and the publication intact.
     */
    public function index(ItemRevision $revision): void
    {
        $rows = $this->rows($revision);
        if ($rows === null) {
            return;
        }

        try {
            DB::transaction(function () use ($revision, $rows): void {
                foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $chunk) {
                    DB::table('revision_search_terms')->insertOrIgnore($chunk);
                }

                DB::table('revision_search_marks')->insertOrIgnore(['item_revision_id' => $revision->id]);
            });
        } catch (QueryException $exception) {
            // A deadlock has already rolled back the caller's whole transaction, which must not continue.
            if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            report($exception);
        }
    }

    /**
     * Keep revisions with a word that starts with one of these query features, and every
     * revision whose words are not known to be complete.
     *
     * @template TModel of ItemRevision
     *
     * @param  EloquentBuilder<TModel>  $revisions
     * @param  list<string>  $terms  Query features from SearchQueryData.
     * @return EloquentBuilder<TModel>
     */
    public function narrow(EloquentBuilder $revisions, array $terms): EloquentBuilder
    {
        $id = $revisions->qualifyColumn('id');
        $candidates = DB::table('revision_search_terms')->select('item_revision_id')->where(function (Builder $ranges) use ($terms): void {
            foreach (SearchQueryData::wordPrefixes($terms) as $prefix) {
                $prefix = mb_substr($prefix, 0, self::MAX_TERM_LENGTH);
                $upper = self::successor($prefix);
                $ranges->orWhere(fn (Builder $range): Builder => $upper === null
                    ? $range->where('term', '>=', $prefix)
                    : $range->where('term', '>=', $prefix)->where('term', '<', $upper));
            }
        });

        return $revisions->where(fn (EloquentBuilder $narrowed) => $narrowed->whereIn($id, $candidates)
            ->orWhereNotExists(fn (Builder $mark): Builder => $mark->from('revision_search_marks')->whereColumn('revision_search_marks.item_revision_id', $id)));
    }

    /**
     * Index every unmarked revision. Rerunning it after an interruption, a failed write or a
     * rollback to a release without the index completes what is missing. Words are prepared
     * outside any transaction, each revision commits on its own, and the run pauses while
     * MySQL is under write pressure.
     *
     * @param  (Closure(int): void)|null  $progress
     */
    public function backfill(?Closure $progress = null): int
    {
        return $this->withBackfillLock(function () use ($progress): int {
            $indexed = 0;
            $after = null;
            while (true) {
                $ids = DB::table('item_revisions')->useWritePdo()
                    ->whereNotExists(fn (Builder $mark): Builder => $mark->from('revision_search_marks')->whereColumn('revision_search_marks.item_revision_id', 'item_revisions.id'))
                    ->when($after !== null, fn (Builder $query): Builder => $query->where('id', '>', $after))
                    ->orderBy('id')->limit(self::BACKFILL_BATCH_SIZE)->pluck('id')->all();
                if ($ids === []) {
                    return $indexed;
                }

                while ($this->pressure->isUnderPressure()) {
                    Sleep::for(self::PRESSURE_PAUSE_SECONDS)->seconds();
                }

                $revisions = ItemRevision::query()->useWritePdo()->whereKey($ids)->orderBy('id')
                    ->get(['id', 'item_id', 'path', 'metadata', 'native_markdown', 'organisation_id', 'company_id', 'product_id', 'visibility']);
                foreach ($revisions as $revision) {
                    // A revision deleted meanwhile fails its foreign key and is skipped.
                    $this->index($revision);
                }

                $after = (string) end($ids);
                $indexed += $revisions->count();
                $progress?->__invoke($revisions->count());
            }
        });
    }

    /** @return list<array{term: string, item_revision_id: string}>|null Null when the revision cannot be read. */
    private function rows(ItemRevision $revision): ?array
    {
        if (! is_array($revision->metadata['item'] ?? null)) {
            // Snapshot reads cannot hydrate a revision without item metadata, so it has no words to find.
            return [];
        }

        try {
            // Snapshot hydration reads stored values, which Eloquent syncs only after the created event.
            // The trust level does not affect the words, so the revision is read without the source.
            $item = $this->snapshots->item($revision->newFromBuilder([...$revision->getAttributes(), SourceTrustService::CURRENT_LEVEL_ATTRIBUTE => null]), shouldLoadDetails: false);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $words = [];
        foreach ($item->sections as $section) {
            foreach ([...SearchQueryData::words($item->title.' '.$section->heading), ...SearchQueryData::words($section->body)] as $word) {
                $words[mb_substr($word, 0, self::MAX_TERM_LENGTH)] = true;
            }
        }

        return array_map(static fn (int|string $term): array => ['term' => (string) $term, 'item_revision_id' => $revision->id], array_keys($words));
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
            throw new RuntimeException('The revision search index is already being backfilled.');
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }
}
