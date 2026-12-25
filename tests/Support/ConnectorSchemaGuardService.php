<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Assert;

/** Keeps runtime fixtures on the schema created by the application's normal migrations. */
final class ConnectorSchemaGuardService
{
    /** @var array<string, mixed> */
    private array $schema;

    private int $migrationCount;

    private bool $isGuarding = true;

    public function __construct()
    {
        $this->schema = self::snapshot();
        $this->migrationCount = DB::table('migrations')->count();
        DB::connection()->beforeExecuting(function (string $sql): void {
            if ($this->isGuarding && preg_match('/^\s*(create|alter|drop|rename|truncate)\b/i', $sql) === 1) {
                throw new LogicException('Connector fixtures may only use the frozen schema.');
            }
        });
    }

    public function finish(): void
    {
        $this->isGuarding = false;
        Assert::assertSame($this->migrationCount, DB::table('migrations')->count());
        Assert::assertEquals($this->schema, self::snapshot());
    }

    /**
     * Compare names, types, keys, checks and view definitions independently of the DDL guard.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        $snapshot = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $snapshot['tables'][$table] = [
                'columns' => Schema::getColumns($table),
                'indexes' => Schema::getIndexes($table),
                'foreign_keys' => Schema::getForeignKeys($table),
            ];
        }

        $snapshot['views'] = Schema::getViews();
        $snapshot['checks'] = match (DB::connection()->getDriverName()) {
            'sqlite' => DB::select("select name, sql from sqlite_master where type = 'table' order by name"),
            'pgsql' => DB::select("select conrelid::regclass::text as table_name, conname, pg_get_constraintdef(oid) as definition
                from pg_constraint where contype = 'c' and connamespace = current_schema()::regnamespace order by table_name, conname"),
            'mysql', 'mariadb' => DB::select('select constraint_name, check_clause from information_schema.check_constraints
                where constraint_schema = database() order by constraint_name, check_clause'),
        };

        return $snapshot;
    }
}
