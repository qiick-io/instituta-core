<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Exceptions\SourceScopeRewriteException;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\SearchIndexWriterService;
use App\Services\SourceWritePressureService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Rewrites physical rows in pages and publishes their destination in one source transaction. */
final readonly class RewriteSourceScopeAction
{
    private const int ITEM_BATCH = 25;

    private const int ROW_BATCH = 250;

    /** A historical row can contain a whole document, including its sections and tables. */
    private const int REVISION_BATCH = 4;

    public function __construct(
        private SourceWritePressureService $pressure,
        private SearchIndexWriterService $search,
        private ActivityEventLoggerService $activity,
    ) {}

    /** Return false to defer the remaining pages when the database is busy. The caller holds the source sync lease. */
    public function execute(Source $source, string $rewriteId): bool
    {
        if ($source->scope_rewrite_company_id === null) {
            throw new SourceScopeRewriteException('move_missing_destination');
        }

        $columns = [
            'organisation_id' => $source->organisation_id,
            'company_id' => $source->scope_rewrite_company_id,
            'product_id' => $source->scope_rewrite_product_id,
        ];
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
                $revisions = DB::table('item_revisions')->whereIn('id', $rows->pluck('id')->all())
                    ->lockForUpdate()->get(['id', 'metadata']);
                foreach ($revisions as $revision) {
                    $metadata = json_decode((string) $revision->metadata, true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($metadata) || ! is_array($metadata['item'] ?? null)) {
                        throw new SourceScopeRewriteException('move_invalid_revision');
                    }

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

        return $this->commit(function () use ($source, $rewriteId, $columns): void {
            Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
            $current = Source::query()->whereKey($source->id)->where('scope_rewrite_id', $rewriteId)->lockForUpdate()->first();
            if ($current === null) {
                return;
            }

            $this->complete($current, $columns);
        });
    }

    /** @param  array{organisation_id: string, company_id: string, product_id: string|null}  $columns */
    private function complete(Source $source, array $columns): void
    {
        $actor = User::query()->find($source->scope_rewrite_actor_id);
        $previous = [...Arr::only($source->getRawOriginal(), Source::SCOPE_FIELDS), 'is_shared' => $source->is_shared];
        $shouldShare = $source->scope_rewrite_keeps_sharing && $source->is_shared;
        if ($shouldShare) {
            app(ResetLegacySourceSharingAction::class)->execute();
            $source->refresh();
        }

        $destination = [
            ...$columns,
            'scope_type' => $columns['product_id'] === null ? ScopeTypeEnum::Company->value : ScopeTypeEnum::Product->value,
            'is_shared' => $shouldShare,
        ];
        $source->forceFill([
            ...$destination,
            'scope_rewrite_id' => null,
            'scope_rewrite_company_id' => null,
            'scope_rewrite_product_id' => null,
            'scope_rewrite_actor_id' => null,
            'scope_rewrite_keeps_sharing' => false,
            'scope_rewrite_deferrals' => 0,
            'scope_rewrite_failed_reason' => null,
        ]);
        if ($source->isDirty('company_id')) {
            app(ResetSourceApprovalsAction::class)->execute($source, $actor);
        } else {
            $source->save();
        }

        SourcePolicyRequest::invalidate($source);
        $this->activity->log('sources', 'source.moved', 'source.moved', $source, $actor, [
            'organisation_id' => $source->organisation_id,
            'from' => $previous,
            'to' => $destination,
            'is_sharing_reconfirmed' => $shouldShare,
        ]);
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
