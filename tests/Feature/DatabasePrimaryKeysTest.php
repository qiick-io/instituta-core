<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Laravel Cloud's managed MySQL (and DigitalOcean's) sets sql_require_primary_key, which
 * refuses CREATE TABLE without a primary key, so one keyless table stops a fresh install.
 */

/**
 * @return list<string>
 */
function tablesWithoutPrimaryKey(?string $connection = null): array
{
    $schema = Schema::connection($connection);
    // SQLite's FTS5 index (item_sections_fts) is a virtual table, which has no primary key by design.
    $virtualTables = $schema->getConnection()->getDriverName() === 'sqlite'
        ? DB::connection($connection)->table('sqlite_master')->where('sql', 'like', 'CREATE VIRTUAL TABLE%')->pluck('name')->all()
        : [];

    return collect($schema->getTableListing(schemaQualified: false))
        ->diff($virtualTables)
        ->reject(fn (string $table): bool => collect($schema->getIndexes($table))->contains('primary', true))
        ->values()
        ->all();
}

it('gives every table of the fresh schema a primary key', function (): void {
    expect(Schema::getTableListing(schemaQualified: false))->toContain('user_group_user', 'user_group_role')
        ->and(tablesWithoutPrimaryKey())->toBe([]);
});

it('reports a table without a primary key', function (): void {
    Schema::create('keyless_probe', function ($table): void {
        $table->unsignedBigInteger('left_id');
        $table->unsignedBigInteger('right_id');
        $table->unique(['left_id', 'right_id']);
    });

    expect(tablesWithoutPrimaryKey())->toBe(['keyless_probe']);
});

it('keys the group pivots on their pair', function (): void {
    $primaryColumns = fn (string $table): ?array => collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? null;

    expect($primaryColumns('user_group_user'))->toBe(['user_group_id', 'user_id'])
        ->and($primaryColumns('user_group_role'))->toBe(['user_group_id', 'role_id']);
});

it('installs on MySQL with sql_require_primary_key on', function (): void {
    if (config('database.default') !== 'mysql') {
        $this->markTestSkipped('Runs on MySQL only: the CI job sets DB_CONNECTION=mysql.');
    }

    // Its own database and session: the test database stays in RefreshDatabase's transaction,
    // and setting this restricted variable needs a user with SYSTEM_VARIABLES_ADMIN.
    $database = config('database.connections.mysql.database').'_primary_keys';
    config(['database.connections.primary_keys' => config('database.connections.mysql')]);
    DB::connection('primary_keys')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('primary_keys')->statement("CREATE DATABASE `{$database}`");
    DB::purge('primary_keys');
    config(['database.connections.primary_keys.database' => $database]);

    try {
        DB::connection('primary_keys')->statement('SET SESSION sql_require_primary_key = ON');

        expect(Artisan::call('migrate', ['--database' => 'primary_keys', '--force' => true]))->toBe(0)
            ->and(tablesWithoutPrimaryKey('primary_keys'))->toBe([]);
    } finally {
        DB::connection('primary_keys')->statement("DROP DATABASE IF EXISTS `{$database}`");
        DB::purge('primary_keys');
    }
});
