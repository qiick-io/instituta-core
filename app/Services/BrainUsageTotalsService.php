<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/** Adds counts to the daily usage totals. Writers call `shareOrganisation()` first in their transaction. */
final class BrainUsageTotalsService
{
    public const array NO_CALLS = [
        'calls' => 0, 'tasks' => 0, 'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 0,
        'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
    ];

    public const array NO_ITEM_HITS = ['context_hits' => 0, 'search_hits' => 0, 'read_hits' => 0, 'lesson_deliveries' => 0, 'omitted_hits' => 0];

    public const array NO_RESPONSES = ['calls' => 0, 'session_delivered_items' => 0, 'repeated_items' => 0, 'omitted_items' => 0, 'omission_candidates' => 0];

    private const int RETENTION_MONTHS = 25;

    private const int BATCH_SIZE = 500;

    /** Totals before this day are pruned and must not be written again. */
    public static function firstKeptDay(): string
    {
        return CarbonImmutable::now('UTC')->startOfDay()->subMonthsNoOverflow(self::RETENTION_MONTHS)->toDateString();
    }

    /** Client erasure holds this row exclusively, so it never interleaves with a writer of totals. */
    public function shareOrganisation(string $organisationId, bool $shouldWait = true): void
    {
        $connection = DB::connection();
        $organisation = $connection->table('organisations')->where('id', $organisationId);
        if (! $shouldWait && $connection instanceof MySqlConnection && ! $connection->isMaria()) {
            $organisation->lock('for share nowait')->first(['id']);

            return;
        }

        $organisation->sharedLock()->first(['id']);
    }

    /** @param list<array<string, int|string|null>> $rows */
    public function addCalls(array $rows): void
    {
        $this->add('brain_call_days', $rows, ['day', 'bucket'], array_keys(self::NO_CALLS));
    }

    /** @param list<array<string, int|string|null>> $rows */
    public function addItems(array $rows): void
    {
        $this->add('brain_item_days', $rows, ['item_id', 'day', 'section_key'], array_keys(self::NO_ITEM_HITS));
    }

    /** @param list<array<string, int|string|null>> $rows */
    public function addResponses(array $rows): void
    {
        $this->add('brain_response_days', $rows, ['day', 'bucket'], array_keys(self::NO_RESPONSES));
    }

    /**
     * @param  literal-string  $table
     * @param  list<array<string, int|string|null>>  $rows
     * @param  non-empty-list<non-empty-string>  $key
     * @param  list<literal-string>  $counters
     */
    private function add(string $table, array $rows, array $key, array $counters): void
    {
        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $increments = [];
        foreach ($counters as $counter) {
            $increments[$counter] = new Expression("{$table}.{$counter} + ".($isMysql ? "values({$counter})" : "excluded.{$counter}"));
        }

        // Every writer locks rows in key order.
        usort($rows, static fn (array $left, array $right): int => array_map(static fn (string $column) => $left[$column], $key)
            <=> array_map(static fn (string $column) => $right[$column], $key));
        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            DB::table($table)->upsert($batch, $key, $increments);
        }
    }
}
