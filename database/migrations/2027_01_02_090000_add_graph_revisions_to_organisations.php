<?php

declare(strict_types=1);

use App\Services\GraphRevisionService;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Two counters per organisation that the database bumps in the writing transaction: one for
 * the graph (items, links, sources, proposals, gap reports) and one for access (grants,
 * principals, groups, memberships, roles, companies, products). Triggers catch every write,
 * including bulk query-builder writes, so no code path can forget a bump.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (GraphRevisionService::COUNTERS as $column) {
            if (! Schema::hasColumn('organisations', $column)) {
                Schema::table('organisations', function (Blueprint $table) use ($column): void {
                    $table->unsignedBigInteger($column)->default(0);
                });
            }
        }

        $connection = DB::connection();

        try {
            if ($connection->getDriverName() === 'pgsql') {
                // A failed DDL statement aborts the current PostgreSQL transaction level.
                $connection->transaction(fn () => $this->installTriggers($connection));
            } else {
                $this->installTriggers($connection);
            }
        } catch (QueryException $exception) {
            // MySQL binary logging without SUPER, or a user without TRIGGER: keep the app working.
            $driverError = (int) ($exception->errorInfo[1] ?? 0);
            if (! in_array($driverError, [1142, 1227, 1419], true) && $exception->getCode() !== '42501') {
                throw $exception;
            }

            $this->dropTriggers($connection);
            Log::warning('The graph revision triggers were not installed because the migration user lacks permission. The graph page will not reuse a loaded brain across visits.');
        }
    }

    public function down(): void
    {
        $this->dropTriggers(DB::connection());

        foreach (GraphRevisionService::COUNTERS as $column) {
            if (Schema::hasColumn('organisations', $column)) {
                Schema::table('organisations', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function installTriggers(Connection $connection): void
    {
        $this->dropTriggers($connection);

        foreach (GraphRevisionService::TRIGGERED_TABLES as $table => [$column, $organisation]) {
            $matches = static fn (string $row): string => str_contains($organisation, 'nullable:')
                ? sprintf('(%1$s IS NULL OR organisations.id = %1$s)', str_replace(['nullable:', '{row}'], ['', $row], $organisation))
                : 'organisations.id = '.str_replace('{row}', $row, $organisation);
            $bump = static fn (string $where): string => "UPDATE organisations SET {$column} = {$column} + 1 WHERE {$where}";

            match ($connection->getDriverName()) {
                'pgsql' => $this->installPostgresTrigger($connection, $table, $bump($matches('NEW')), $bump($matches('OLD'))),
                default => $this->installRowTriggers($connection, $table, [
                    'INSERT' => $bump($matches('NEW')),
                    'UPDATE' => $bump($matches('NEW').' OR '.$matches('OLD')),
                    'DELETE' => $bump($matches('OLD')),
                ]),
            };
        }
    }

    /**
     * @param  array<string, string>  $statements
     */
    private function installRowTriggers(Connection $connection, string $table, array $statements): void
    {
        foreach ($statements as $event => $statement) {
            $name = GraphRevisionService::triggerName($table, $event);
            $connection->statement($connection->getDriverName() === 'sqlite'
                ? "CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW BEGIN {$statement}; END"
                : "CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW {$statement}");
        }
    }

    private function installPostgresTrigger(Connection $connection, string $table, string $forNew, string $forOld): void
    {
        $name = GraphRevisionService::triggerName($table);
        $connection->statement(<<<SQL
            CREATE OR REPLACE FUNCTION {$name}() RETURNS trigger AS $$
            BEGIN
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    {$forNew};
                END IF;
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    {$forOld};
                END IF;
                RETURN NULL;
            END
            $$ LANGUAGE plpgsql
            SQL);
        $connection->statement("CREATE TRIGGER {$name} AFTER INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
    }

    private function dropTriggers(Connection $connection): void
    {
        foreach (array_keys(GraphRevisionService::TRIGGERED_TABLES) as $table) {
            if ($connection->getDriverName() === 'pgsql') {
                $name = GraphRevisionService::triggerName($table);
                $connection->statement("DROP TRIGGER IF EXISTS {$name} ON {$table}");
                $connection->statement("DROP FUNCTION IF EXISTS {$name}()");

                continue;
            }

            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $connection->statement('DROP TRIGGER IF EXISTS '.GraphRevisionService::triggerName($table, $event));
            }
        }
    }
};
