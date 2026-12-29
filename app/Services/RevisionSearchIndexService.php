<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\SearchQueryData;
use App\Models\ItemRevision;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDOException;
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

    private const int MYSQL_LOCK_WAIT_TIMEOUT = 1205;

    /** Seconds the backfill waits for a row lock, so source removal and erasure are never held up for long. */
    private const int BACKFILL_LOCK_WAIT_SECONDS = 5;

    public function __construct(private VaultSnapshotService $snapshots, private SourceWritePressureService $pressure) {}

    /**
     * Write the words and then the mark in one short transaction. Inside a publication it runs
     * in a savepoint, so a failure leaves the revision unmarked and the publication intact.
     *
     * @return bool Whether the revision is now marked complete.
     */
    public function index(ItemRevision $revision): bool
    {
        $rows = $this->rows($revision);
        if ($rows === null) {
            return false;
        }

        try {
            return DB::transaction(function () use ($revision, $rows): bool {
                foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $chunk) {
                    DB::table('revision_search_terms')->insertOrIgnore($chunk);
                }

                // MySQL's INSERT IGNORE also skips a revision deleted meanwhile, which then has no mark.
                return DB::table('revision_search_marks')->insertOrIgnore(['item_revision_id' => $revision->id]) === 1;
            });
        } catch (QueryException|DeadlockException $exception) {
            // Laravel wraps concurrency errors of a nested transaction. Only a lock wait timeout that
            // undid just its own statement leaves the caller's transaction usable. A deadlock, or a
            // timeout under innodb_rollback_on_timeout, has rolled it back, and a later write would
            // autocommit, so the caller must fail and retry.
            if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($exception)
                && ! (self::isLockWaitTimeout($exception) && ! self::rollsBackTransactionOnTimeout())) {
                throw $exception;
            }

            report($exception);

            return false;
        }
    }

    /** MySQL rolls back the whole transaction on a lock wait timeout only with this server option. */
    private static function rollsBackTransactionOnTimeout(): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            // Error 1205 comes from MySQL only.
            return false;
        }

        return (int) (DB::selectOne('SELECT @@GLOBAL.innodb_rollback_on_timeout AS enabled')->enabled ?? 1) !== 0;
    }

    /** True for a MySQL lock wait timeout (error 1205), also when wrapped. */
    private static function isLockWaitTimeout(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException && ($current->errorInfo[1] ?? null) === self::MYSQL_LOCK_WAIT_TIMEOUT) {
                return true;
            }
        }

        return false;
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
     * @return array{indexed: int, remaining: int} Remaining revisions stay unmarked and are scanned.
     */
    public function backfill(?Closure $progress = null): array
    {
        return $this->withBackfillLock(function () use ($progress): array {
            $indexed = 0;
            $after = null;
            while (true) {
                $ids = $this->unmarked()->when($after !== null, fn (Builder $query): Builder => $query->where('id', '>', $after))
                    ->orderBy('id')->limit(self::BACKFILL_BATCH_SIZE)->pluck('id')->all();
                if ($ids === []) {
                    // Revisions deleted meanwhile are gone from this count, revisions that failed are not.
                    return ['indexed' => $indexed, 'remaining' => $this->unmarked()->count()];
                }

                while ($this->pressure->isUnderPressure()) {
                    Sleep::for(self::PRESSURE_PAUSE_SECONDS)->seconds();
                }

                $revisions = ItemRevision::query()->useWritePdo()->whereKey($ids)->orderBy('id')
                    ->get(['id', 'item_id', 'path', 'metadata', 'native_markdown', 'organisation_id', 'company_id', 'product_id', 'visibility']);
                $batch = 0;
                foreach ($revisions as $revision) {
                    // A revision deleted meanwhile fails its foreign key and is not counted.
                    $batch += (int) $this->index($revision);
                }

                $after = (string) end($ids);
                $indexed += $batch;
                $progress?->__invoke($batch);
            }
        });
    }

    private function unmarked(): Builder
    {
        return DB::table('item_revisions')->useWritePdo()
            ->whereNotExists(fn (Builder $mark): Builder => $mark->from('revision_search_marks')->whereColumn('revision_search_marks.item_revision_id', 'item_revisions.id'));
    }

    /** @return list<array{term: string, item_revision_id: string}>|null Null when the revision cannot be read. */
    private function rows(ItemRevision $revision): ?array
    {
        if (! is_array($revision->metadata['item'] ?? null)) {
            // Snapshot reads cannot hydrate a revision without item metadata, so it has no words to find.
            return [];
        }

        // All approved native lessons use the same citation shell. Its heading and title
        // produce the same terms without hydrating and parsing the revision for each approval.
        if ($revision->getRawOriginal('native_markdown') === AgentLessonService::SHELL
            && ($revision->metadata['item']['title'] ?? null) === AgentLessonService::TITLE
            && AgentLessonService::isReservedPath($revision->path)) {
            $words = SearchQueryData::words(AgentLessonService::TITLE.' '.ltrim(AgentLessonService::SHELL, '# '));

            return array_map(static fn (string $term): array => ['term' => $term, 'item_revision_id' => $revision->id], array_values(array_unique($words)));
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

        $previousWait = $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', [], false)->seconds ?? null;
        $connection->statement('SET SESSION innodb_lock_wait_timeout = '.self::BACKFILL_LOCK_WAIT_SECONDS);

        try {
            return $work();
        } finally {
            if (is_numeric($previousWait)) {
                $connection->statement('SET SESSION innodb_lock_wait_timeout = '.(int) $previousWait);
            }
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }
}
