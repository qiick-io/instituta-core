<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\Item;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Str;

/**
 * Structured tables (tokens, registries) inside the session perimeter.
 */
final class BrainTablesService
{
    public const int PAGE_SIZE = 50;

    /**
     * @return CursorPaginator<int, array{id: string, table_key: string, item_id: string, item_title: string, item_path: string, columns: list<mixed>, row_count: int}>
     */
    public function list(PerimeterData $perimeter): CursorPaginator
    {
        return StructuredTable::query()
            ->with(['item:id,title,path'])
            ->whereHas('item', static function ($query) use ($perimeter): void {
                $query->withinPerimeter($perimeter);
            })
            ->withCount('rows')
            ->orderBy('table_key')->orderBy('id')
            ->cursorPaginate(self::PAGE_SIZE)
            ->through(static fn (StructuredTable $table): array => [
                'id' => $table->id,
                'table_key' => $table->table_key,
                'item_id' => $table->item_id,
                'item_title' => $table->item->title ?? '',
                'item_path' => $table->item->path ?? '',
                'columns' => $table->columns,
                'row_count' => (int) $table->rows_count,
            ]);
    }

    /**
     * @return array{id: string, table_key: string, item_id: string, item_title: string, item_path: string, columns: list<string>, rows: list<array<string, mixed>>, pagination: array{previous: string|null, next: string|null}}|null
     */
    public function show(PerimeterData $perimeter, string $itemId, string $tableKey): ?array
    {
        /** @var Item|null $item */
        $item = app(ItemReferenceService::class)->named($perimeter, $itemId)
            ->first();

        if ($item === null) {
            return null;
        }

        /** @var StructuredTable|null $table */
        $table = $item->structuredTables()
            ->where('table_key', $tableKey)
            ->first();

        if ($table === null) {
            return null;
        }

        $columnKeys = [];
        foreach ($table->columns as $column) {
            $columnKeys[] = is_string($column) ? $column : (string) $column;
        }

        $page = $table->rows()->orderBy('position')->orderBy('id')->cursorPaginate(self::PAGE_SIZE);
        $rows = $page->getCollection()
            ->map(static function (StructuredRow $row) use ($columnKeys): array {
                $values = $row->values;
                $cells = [];
                foreach ($columnKeys as $column) {
                    $cells[$column] = $values[$column] ?? null;
                }

                return $cells;
            })
            ->values()
            ->all();

        return [
            'id' => $table->id,
            'table_key' => $table->table_key,
            'item_id' => $item->id,
            'item_title' => $item->title,
            'item_path' => $item->path,
            'columns' => $columnKeys,
            'rows' => array_values($rows),
            'pagination' => ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
        ];
    }

    /**
     * The same stable row order applies to live and pinned table reads. Historical rows are
     * embedded in the immutable item revision, so paging bounds the returned page.
     *
     * @param  array<string, mixed>|null  $filter
     * @return array{rows: list<array<string, mixed>>, next_cursor: string|null, rows_total: int|null}
     */
    public function contractRows(StructuredTable $table, ?array $filter, ?string $cursor): array
    {
        $query = $table->rows()->orderBy('position')->orderBy('id');
        // shortcut: the revision comes from input capped by AssetReader::MAX_BYTES (20 MiB),
        // NativeProposalIntakeService::MAX_BODY_BYTES or ProposeNativeBatchAction::MAX_BODY_BYTES.
        // Query historical rows directly once they move out of the revision blob.
        $storedRows = $table->relationLoaded('rows') ? $table->rows : null;
        $anchor = null;
        if ($cursor !== null) {
            if (Str::isUuid($cursor)) {
                $anchor = $storedRows !== null
                    ? $storedRows->firstWhere('id', $cursor)
                    : $table->rows()->whereKey($cursor)->first(['id', 'position']);
            }

            if ($anchor === null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The table cursor is invalid. Start the list again.');
            }
        }

        $total = $filter === null || $filter === [] ? ($storedRows?->count() ?? $query->count()) : null;
        $candidates = $storedRows?->sortBy(['position', 'id'])->lazy() ?? $this->liveTableRows($query, $anchor);
        $rows = [];
        $lastId = null;
        foreach ($candidates as $row) {
            if ($storedRows !== null && $anchor !== null && [$row->position, $row->id] <= [$anchor->position, $anchor->id]) {
                continue;
            }

            $values = $row->values;
            if ($filter !== null && ! array_all($filter, static fn (mixed $expected, string|int $column): bool => ($values[$column] ?? null) === $expected)) {
                continue;
            }

            if (count($rows) === self::PAGE_SIZE) {
                return ['rows' => $rows, 'next_cursor' => $lastId, 'rows_total' => $total];
            }

            $rows[] = $values;
            $lastId = $row->id;
        }

        return ['rows' => $rows, 'next_cursor' => null, 'rows_total' => $total];
    }

    /**
     * @param  HasMany<StructuredRow, StructuredTable>  $query
     * @return iterable<StructuredRow>
     */
    private function liveTableRows(HasMany $query, ?StructuredRow $anchor): iterable
    {
        $cursor = $anchor === null ? '' : new Cursor(['position' => $anchor->position, 'id' => $anchor->id]);
        do {
            $page = (clone $query)->cursorPaginate(self::PAGE_SIZE, ['id', 'position', 'values'], cursorName: 'row_cursor', cursor: $cursor);
            yield from $page->items();
            $cursor = $page->nextCursor();
        } while ($cursor !== null);
    }
}
