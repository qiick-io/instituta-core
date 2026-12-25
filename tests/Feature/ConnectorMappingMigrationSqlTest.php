<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

/** The statement the published create migration sends for connector_principal_mappings, without a server. */
function connectorMappingCreateStatement(string $driver): string
{
    $pdo = new class extends PDO
    {
        public function __construct() {}

        public function getAttribute(int $attribute): mixed
        {
            return $attribute === PDO::ATTR_SERVER_VERSION ? '11.4.13' : null;
        }
    };
    $connectionClass = match ($driver) {
        'mysql' => MySqlConnection::class,
        'mariadb' => MariaDbConnection::class,
        'pgsql' => PostgresConnection::class,
        default => SQLiteConnection::class,
    };
    $connection = new $connectionClass($pdo, 'schema_probe', '', ['driver' => $driver, 'name' => 'schema_probe']);
    config(['database.connections.schema_probe' => ['driver' => $driver]]);
    DB::extend('schema_probe', static fn (): Connection => $connection);
    $uuidAsText = static fn (string $column): string => match ($driver) {
        'pgsql' => "{$column}::text",
        'mysql', 'mariadb' => "CAST({$column} AS CHAR(36))",
        default => $column,
    };
    $migration = require database_path('migrations/2026_11_12_220000_create_instituta_tenancy_and_index_tables.php');

    $statements = DB::usingConnection('schema_probe', static fn (): array => $connection->pretend(
        static fn () => (new ReflectionMethod($migration, 'createConnectorRecords'))->invoke($migration, $uuidAsText),
    ));

    return collect($statements)->pluck('query')
        ->sole(static fn (string $query): bool => preg_match('/^create table ["`]connector_principal_mappings["`]/', $query) === 1);
}

// Installed databases ran these exact statements. The MariaDB form must never leak into them.
it('keeps the published connector mapping statement', function (string $driver, string $statement): void {
    expect(connectorMappingCreateStatement($driver))->toBe($statement);
})->with([
    'MySQL' => ['mysql', <<<'SQL'
        create table `connector_principal_mappings` (`id` char(36) not null, `created_at` datetime not null, `updated_at` datetime not null, `organisation_id` char(36) not null, `connection_id` char(36) not null, `subject_kind` varchar(32) not null, `subject_key` char(64) character set ascii collate 'ascii_bin' not null, `principal_id` char(36) null, `group_key` char(64) character set ascii collate 'ascii_bin' null, `principal_key` varchar(36) as (COALESCE(CAST(principal_id AS CHAR(36)), '')) stored, `group_key_normalized` char(64) character set ascii collate 'ascii_bin' as (COALESCE(group_key, '')) stored, `state` varchar(32) not null, `valid_until` datetime null, primary key (`id`))
        SQL],
    'PostgreSQL' => ['pgsql', <<<'SQL'
        create table "connector_principal_mappings" ("id" uuid not null, "created_at" timestamp(0) without time zone not null, "updated_at" timestamp(0) without time zone not null, "organisation_id" uuid not null, "connection_id" uuid not null, "subject_kind" varchar(32) not null, "subject_key" char(64) not null, "principal_id" uuid null, "group_key" char(64) null, "principal_key" varchar(36) not null generated always as (COALESCE(principal_id::text, '')) stored, "group_key_normalized" char(64) not null generated always as (COALESCE(group_key, '')) stored, "state" varchar(32) not null, "valid_until" timestamp(0) without time zone null)
        SQL],
    'SQLite' => ['sqlite', <<<'SQL'
        create table "connector_principal_mappings" ("id" varchar not null, "created_at" datetime not null, "updated_at" datetime not null, "organisation_id" varchar not null, "connection_id" varchar not null, "subject_kind" varchar not null, "subject_key" varchar not null, "principal_id" varchar, "group_key" varchar, "principal_key" varchar as (COALESCE(principal_id, '')) stored, "group_key_normalized" varchar as (COALESCE(group_key, '')) stored, "state" varchar not null, "valid_until" datetime, foreign key("organisation_id", "connection_id") references "source_connections"("organisation_id", "id") on delete cascade, foreign key("organisation_id", "principal_id") references "principals"("organisation_id", "id"), primary key ("id"))
        SQL],
]);

it('gives MariaDB a stored expression that does not depend on CHAR padding', function (): void {
    expect(connectorMappingCreateStatement('mariadb'))
        ->toContain("as (COALESCE(RTRIM(group_key), '')) stored");
});
