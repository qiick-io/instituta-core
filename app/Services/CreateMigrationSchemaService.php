<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Compares app-owned create migrations with the active write schema, independent of migration history. */
final class CreateMigrationSchemaService
{
    /** A later migration widens these counters while preserving their values. */
    private const array EXPANDED_TYPES = [
        'review_decision_entries.position' => 'bigInteger',
        'review_decision_sets.entries_count' => 'bigInteger',
    ];

    public function __construct(private readonly Migrator $migrator) {}

    /** @return list<string> */
    public function problems(DatabaseManager $database): array
    {
        $problems = [];

        foreach ($this->definitions($database) as $connectionName => $tables) {
            $connection = $database->connection($connectionName);
            $schema = $connection->getSchemaBuilder();
            $liveTables = array_fill_keys($schema->getTableListing($schema->getCurrentSchemaName(), false), true);
            if (isset($liveTables[$connection->getTablePrefix().'git_credentials'])) {
                $problems[] = 'Retired Git credential table [git_credentials] is still present.';
            }

            foreach ($tables as $table => $columns) {
                // settings:check owns the expanded schema rather than the original create migration.
                if ($table === 'settings') {
                    continue;
                }

                if (! isset($liveTables[$connection->getTablePrefix().$table])) {
                    $problems[] = "Table [{$table}] is missing.";

                    continue;
                }

                $liveColumns = array_column($schema->getColumns($table), null, 'name');
                if ($table === 'sources') {
                    foreach (array_intersect(['git_credential_id', 'webhook_secret'], array_keys($liveColumns)) as $legacyColumn) {
                        $problems[] = "Retired Git credential column [sources.{$legacyColumn}] is still present.";
                    }
                }
                $legacyJsonColumns = null;

                foreach ($columns as $column) {
                    $name = (string) $column->string('name');
                    $qualifiedName = "{$table}.{$name}";
                    $liveColumn = $liveColumns[$name] ?? null;

                    if ($liveColumn === null) {
                        $problems[] = "Column [{$qualifiedName}] is missing.";

                        continue;
                    }

                    $expectedTypes = $this->typeNames($connection, $column, $qualifiedName);
                    $liveType = $liveColumn['type_name'];

                    // A later migration widens it on MySQL and MariaDB, and audit:check fails while it is narrow.
                    if ($qualifiedName === 'activity_log.description') {
                        $expectedTypes = [...$expectedTypes, 'mediumtext', 'longtext'];
                    }

                    if ($expectedTypes === ['json'] && $liveType === 'longtext' && $connection instanceof MySqlConnection && $connection->isMaria()) {
                        $legacyJsonColumns ??= $this->mariaDbJsonColumnNames($connection, $table);

                        if (in_array($name, $legacyJsonColumns, true)) {
                            $liveType = 'json';
                        }
                    }

                    if ($expectedTypes !== [] && ! in_array($liveType, $expectedTypes, true)) {
                        $problems[] = "Column [{$qualifiedName}] has type [{$liveColumn['type']}], expected [".implode(' or ', $expectedTypes).'].';
                    }

                    // The generated expression defines the value, and engines differ in the metadata they report for it.
                    if ($column->get('storedAs') !== null || $column->get('virtualAs') !== null) {
                        continue;
                    }

                    $isNullable = $column->boolean('nullable');

                    if ($isNullable !== $liveColumn['nullable']) {
                        $problems[] = "Column [{$qualifiedName}] must be ".($isNullable ? 'nullable.' : 'non-nullable.');
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * Older Laravel versions report MariaDB JSON as longtext. The matching
     * JSON_VALID constraint distinguishes JSON storage from unchecked text.
     *
     * @return list<string>
     */
    private function mariaDbJsonColumnNames(MySqlConnection $connection, string $table): array
    {
        /** @var list<object{column_name: string}> $jsonColumns */
        $jsonColumns = $connection->selectFromWriteConnection(<<<'SQL'
            select column_metadata.column_name
            from information_schema.columns as column_metadata
            where column_metadata.table_schema = schema()
                and column_metadata.table_name = ? and column_metadata.data_type = 'longtext'
                and exists (
                    select 1 from information_schema.check_constraints as constraint_metadata
                    where constraint_metadata.constraint_schema = column_metadata.table_schema
                        and constraint_metadata.table_name = column_metadata.table_name
                        and constraint_metadata.check_clause = concat('json_valid(`', replace(column_metadata.column_name, '`', '``'), '`)')
                )
            SQL, [$connection->getTablePrefix().$table]);

        return array_column($jsonColumns, 'column_name');
    }

    /**
     * Capture Laravel's expanded columns (including morphs and timestamps) with isolated DB and
     * cache facades. Raw DDL is suppressed and the app's engine-specific search columns are checked below.
     *
     * @return array<string, array<string, list<ColumnDefinition>>>
     */
    private function definitions(DatabaseManager $database): array
    {
        $defaultConnection = $database->getDefaultConnection();
        $driver = $database->connection()->getDriverName();
        $definitions = [];
        $migrationPaths = $this->migrator->getMigrationFiles(database_path('migrations'));
        $permissionCacheStore = config()->string('permission.cache.store');
        $sandbox = clone app();
        $sandbox->instance('config', new Repository([
            'database' => ['default' => 'preview', 'connections' => ['preview' => ['driver' => 'sqlite', 'database' => ':memory:']]],
            'cache' => ['default' => 'null', 'stores' => [$permissionCacheStore => ['driver' => 'null'], 'null' => ['driver' => 'null']]],
        ]));
        $previewDatabase = new DatabaseManager($sandbox, new ConnectionFactory($sandbox));
        $previewConnection = new class(static fn (): never => throw new LogicException('Schema preview cannot execute queries.'), ':memory:', '', ['driver' => 'sqlite']) extends SQLiteConnection
        {
            /** @var list<Blueprint> */
            private array $blueprints = [];

            /** @return list<Blueprint> */
            public function takeBlueprints(): array
            {
                $blueprints = $this->blueprints;
                $this->blueprints = [];

                return $blueprints;
            }

            public function getSchemaBuilder(): Builder
            {
                $schema = parent::getSchemaBuilder();
                $schema->blueprintResolver(function (Connection $connection, string $table, ?Closure $callback): Blueprint {
                    $blueprint = new class($connection, $table, $callback) extends Blueprint
                    {
                        public function build(): void
                        {
                            // Compiling SQLite foreign keys can query table metadata even in pretend mode.
                        }
                    };
                    $this->blueprints[] = $blueprint;

                    return $blueprint;
                });

                return $schema;
            }
        };
        $previewDatabase->extend('preview', static fn (): Connection => $previewConnection);
        $previewDatabase->connection()->unsetEventDispatcher();
        $cache = Cache::getFacadeRoot();
        DB::swap($previewDatabase);
        Cache::swap(new CacheManager($sandbox));

        try {
            foreach ($migrationPaths as $name => $path) {
                if (! str_contains($name, '_create_')) {
                    continue;
                }

                $migration = require $path;

                if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
                    throw new LogicException("Expected a create migration in [{$name}].");
                }

                $previewConnection->pretend($migration->up(...));
                $connectionName = $migration->getConnection() ?? $defaultConnection;

                foreach ($previewConnection->takeBlueprints() as $blueprint) {
                    foreach ($blueprint->getAddedColumns() as $column) {
                        $definitions[$connectionName][$blueprint->getTable()][] = $column;
                    }
                }
            }
        } finally {
            Cache::swap($cache);
            DB::swap($database);
        }

        $definitions[$defaultConnection]['gap_reports'][] = new ColumnDefinition(['name' => 'resolution', 'type' => 'text', 'nullable' => true]);
        $definitions[$defaultConnection]['gap_reports'][] = new ColumnDefinition(['name' => 'resolution_source_id', 'type' => 'uuid', 'nullable' => true]);

        // The tenancy migration declares these search columns in raw SQL for their respective engines.
        if ($driver === 'pgsql') {
            $definitions[$defaultConnection]['item_sections'][] = new ColumnDefinition(['name' => 'search_vector', 'type' => 'tsvector', 'nullable' => true]);
        } elseif ($driver === 'sqlite') {
            foreach (['section_id', 'item_id', 'organisation_id', 'company_id', 'product_id', 'title', 'summary', 'heading', 'body'] as $name) {
                $definitions[$defaultConnection]['item_sections_fts'][] = new ColumnDefinition(['name' => $name, 'type' => 'fts', 'nullable' => true]);
            }
        }

        return $definitions;
    }

    /**
     * Compare native base types, allowing engine aliases and migrations with valid extension-dependent storage.
     *
     * @return list<string>
     */
    private function typeNames(Connection $connection, ColumnDefinition $column, string $qualifiedName): array
    {
        $type = self::EXPANDED_TYPES[$qualifiedName] ?? (string) $column->string('type');

        return match ($connection->getDriverName()) {
            'sqlite' => match ($type) {
                'char', 'enum', 'string', 'uuid' => ['varchar'],
                'bigInteger', 'integer', 'smallInteger', 'tinyInteger' => ['integer'],
                'boolean' => ['tinyint'],
                'dateTime', 'timestamp' => ['datetime'],
                'json', 'jsonb' => $connection->getConfig($type === 'json' ? 'use_native_json' : 'use_native_jsonb') ? [$type] : ['text'],
                'longText', 'mediumText', 'text' => ['text'],
                'fts' => [''],
                'date' => [$type],
                default => [],
            },
            'pgsql' => match ($type) {
                'char' => ['bpchar'],
                'enum', 'string' => ['varchar'],
                'bigInteger' => ['int8'],
                'integer' => ['int4'],
                'smallInteger', 'tinyInteger' => ['int2'],
                'boolean' => ['bool'],
                'dateTime', 'timestamp' => ['timestamp'],
                'longText', 'mediumText', 'text' => ['text'],
                'jsonb' => (string) $column->string('name') === 'vector' ? ['jsonb', 'vector'] : ['jsonb'],
                'date', 'json', 'tsvector', 'uuid' => [$type],
                default => [],
            },
            'mysql', 'mariadb' => match ($type) {
                'string' => ['varchar'],
                'uuid' => ['char', 'uuid'],
                'bigInteger' => ['bigint'],
                'integer' => ['int'],
                'smallInteger' => ['smallint'],
                'boolean', 'tinyInteger' => ['tinyint'],
                'json', 'jsonb' => ['json'],
                'dateTime', 'longText', 'mediumText' => [strtolower($type)],
                'char', 'date', 'enum', 'text', 'timestamp' => [$type],
                default => [],
            },
            default => [],
        };
    }
}
