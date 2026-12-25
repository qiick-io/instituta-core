<?php

declare(strict_types=1);

use App\Services\CreateMigrationSchemaService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Here because PostgreSQL builds an index concurrently only outside the transaction of the default suites.
afterEach(fn () => migrateAgainAfterwards());

it('completes the activity log after a stopped upgrade, online where the database can', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    $lockTimeout = static fn (): mixed => DB::getDriverName() === 'sqlite' ? null : DB::scalar($isPostgres ? "select current_setting('lock_timeout')" : 'select @@session.lock_wait_timeout');
    $before = $lockTimeout();
    Schema::table('activity_log', static fn ($table) => $table->dropIndex('activity_log_content_hash_index'));

    if ($isPostgres) {
        // What a stopped concurrent build leaves behind.
        DB::statement("update pg_index set indisvalid = false where indexrelid = 'activity_log_request_id_index'::regclass");
        DB::statement('drop trigger activity_log_fill_chain_key on activity_log');
        // Stopped after the unique index was built, before it became a constraint.
        DB::statement('alter table activity_log drop constraint activity_log_chain_position_unique');
        DB::statement('create unique index concurrently activity_log_chain_position_unique on activity_log (chain_partition, chain_position)');
    } elseif (DB::connection() instanceof MySqlConnection) {
        DB::statement('alter table activity_log alter column chain_key drop default');
    }

    $builds = [];
    DB::listen(function (QueryExecuted $query) use (&$builds): void {
        if (preg_match('/(?:add|create) index/', $query->sql) === 1) {
            $builds[] = $query->sql;
        }
    });

    $migration = require database_path('migrations/2026_12_22_210000_adopt_audit_activity_log_schema.php');
    $migration->up();

    $organisationId = (string) Str::uuid7();
    DB::table('activity_log')->insert(['public_id' => (string) Str::uuid7(), 'description' => 'previous release', 'organisation_id' => strtoupper($organisationId), 'created_at' => now('UTC')]);

    expect(DB::table('activity_log')->where('description', 'previous release')->value('chain_key'))->toBe($organisationId)
        ->and(Schema::hasIndex('activity_log', 'activity_log_content_hash_index'))->toBeTrue()
        ->and($lockTimeout())->toBe($before)
        ->and($migration->withinTransaction)->toBeFalse()
        ->and($builds)->toHaveCount($isPostgres ? 2 : 1);

    if ($isPostgres) {
        expect($builds)->each->toContain('concurrently')
            ->and(DB::scalar("select count(*) from pg_index where indrelid = 'activity_log'::regclass and not indisvalid"))->toBe(0)
            ->and(DB::scalar("select contype from pg_constraint where conrelid = 'activity_log'::regclass and conname = 'activity_log_chain_position_unique'"))->toBe('u');
    }
});

it('widens the description without changing its other attributes, never shrinks it and restores the lock limit', function (string $type, string $widened): void {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Only MySQL and MariaDB limit a TEXT column to 65,535 bytes.');
    }

    $describe = static fn (): array => array_column(Schema::getColumns('activity_log'), null, 'name')['description'];
    $lockTimeout = DB::scalar('select @@session.lock_wait_timeout');
    DB::statement("alter table activity_log modify description {$type} character set utf8mb4 collate utf8mb4_bin not null comment 'kept'");

    (require database_path('migrations/2026_12_25_100000_widen_activity_log_description.php'))->up();

    expect($describe())->toMatchArray(['type_name' => $widened, 'nullable' => false, 'collation' => 'utf8mb4_bin', 'comment' => 'kept'])
        ->and(DB::scalar('select @@session.lock_wait_timeout'))->toBe($lockTimeout)
        ->and(app(CreateMigrationSchemaService::class)->problems(DB::getFacadeRoot()))->toBe([]);
})->with([['text', 'mediumtext'], ['longtext', 'longtext']]);
