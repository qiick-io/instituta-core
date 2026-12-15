<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\SearchIndexWriterService;
use App\Services\SourceWritePressureService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Rewrites source-owned index rows in committed pages while the source is excluded from content reads. */
final readonly class RewriteSourceScopeAction
{
    private const int ITEM_BATCH = 25;

    private const int ROW_BATCH = 250;

    /** A historical row can contain a whole document, including its sections and tables. */
    private const int REVISION_BATCH = 4;

    public function __construct(private SourceWritePressureService $pressure, private SearchIndexWriterService $search) {}

    /** Return false to defer the remaining pages when the database is busy. The caller holds the source sync lease. */
    public function execute(Source $source, string $rewriteId): bool
    {
        $columns = ['organisation_id' => $source->organisation_id, 'company_id' => $source->company_id, 'product_id' => $source->product_id];
        $items = DB::table('items')->useWritePdo()->where('source_id', $source->id);

        // Update each item's children before its own scope; a committed item marks that group complete.
        $itemsToMove = $this->remaining(clone $items, $columns);
        foreach ($itemsToMove->select('id')->lazyById(self::ITEM_BATCH)->pluck('id')->chunk(self::ITEM_BATCH) as $batch) {
            $itemIds = $batch->all();
            foreach (['item_sections' => 'item_id', 'structured_tables' => 'item_id', 'structured_rows' => 'item_id', 'item_links' => 'from_item_id'] as $table => $foreignKey) {
                if (! $this->rewriteRows($this->remaining(DB::table($table)->whereIn($foreignKey, $itemIds), $columns), $columns)) {
                    return false;
                }
            }

            if (! $this->commit(function () use ($items, $itemIds, $columns): void {
                $this->search->moveItems((clone $items)->whereIn('id', $itemIds)->select('id'), $columns);
                (clone $items)->whereIn('id', $itemIds)->update($columns);
            })) {
                return false;
            }
        }

        // Revisions, aliases and changes can outlive their live item.
        foreach (['item_aliases', 'item_changes'] as $table) {
            if (! $this->rewriteRows($this->remaining(DB::table($table)->where('source_id', $source->id), $columns), $columns)) {
                return false;
            }
        }

        $revisions = $this->remaining(DB::table('item_revisions')->where('source_id', $source->id), $columns);
        if (! $revisions->useWritePdo()->select('id')->chunkById(self::REVISION_BATCH, function (Collection $rows) use ($columns): bool {
            return $this->commit(function () use ($rows, $columns): void {
                foreach (ItemRevision::query()->whereKey($rows->pluck('id')->all())->lockForUpdate()->get() as $revision) {
                    $metadata = $revision->metadata;
                    $metadata['item'] = array_replace($metadata['item'], $columns);
                    $encoded = json_encode($metadata, JSON_THROW_ON_ERROR);

                    // Snapshots hydrate this payload and sync deduplicates by the same encoded bytes.
                    DB::table('item_revisions')->where('id', $revision->id)->update([
                        ...$columns,
                        'metadata' => $encoded,
                        'revision_hash' => hash('sha256', $encoded),
                    ]);
                }
            });
        })) {
            return false;
        }

        return $this->commit(function () use ($source, $rewriteId): void {
            Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
            Source::query()->whereKey($source->id)->where('scope_rewrite_id', $rewriteId)->update(['scope_rewrite_id' => null]);
        });
    }

    /** @param array{organisation_id: string, company_id: string|null, product_id: string|null} $columns */
    private function remaining(Builder $query, array $columns): Builder
    {
        return $query->where(function (Builder $rows) use ($columns): void {
            foreach ($columns as $column => $value) {
                if ($value === null) {
                    $rows->orWhereNotNull($column);
                } else {
                    $rows->orWhere($column, '!=', $value)->orWhereNull($column);
                }
            }
        });
    }

    /** @param array{organisation_id: string, company_id: string|null, product_id: string|null} $columns */
    private function rewriteRows(Builder $query, array $columns): bool
    {
        return (clone $query)->useWritePdo()->select('id')->chunkById(self::ROW_BATCH, function (Collection $rows) use ($query, $columns): bool {
            return $this->commit(function () use ($query, $rows, $columns): void {
                (clone $query)->whereIn('id', $rows->pluck('id')->all())->update($columns);
            });
        });
    }

    /** @param  Closure(): void  $write */
    private function commit(Closure $write): bool
    {
        if ($this->pressure->isUnderPressure()) {
            return false;
        }

        DB::transaction($write, attempts: 3);

        return true;
    }
}
