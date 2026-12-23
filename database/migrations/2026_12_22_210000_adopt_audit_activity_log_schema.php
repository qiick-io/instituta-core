<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\IndexDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the laravel-audit columns and indexes to the existing activity log and keeps every row.
 * Each step checks what is already there, because MySQL commits every schema change on its own.
 *
 * The running release keeps writing audit rows meanwhile: on MySQL and MariaDB every step is online
 * or fails. On PostgreSQL the indexes are built concurrently, but one step blocks the table: the
 * generated column rewrites it. A step that cannot get its table lock gives up instead of queueing
 * every writer behind it.
 *
 * The previous release inserts rows without a chain key. The database fills it in from here on, so its
 * late rows still join the chain of their organisation. Adding that rule waits for open transactions,
 * so the rows it did not cover are all committed when the last step updates them.
 */
return new class extends Migration
{
    private const string TABLE = 'activity_log';

    private const int LOCK_WAIT_SECONDS = 5;

    /** Each step commits on its own, so on PostgreSQL no lock lasts longer than one step. A stopped run continues where it was. */
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = Schema::getConnection();

        [$read, $set, $limit] = match (true) {
            $connection instanceof MySqlConnection => ['select @@session.lock_wait_timeout', 'set session lock_wait_timeout = %s', (string) self::LOCK_WAIT_SECONDS],
            $connection->getDriverName() === 'pgsql' => ["select current_setting('lock_timeout')", "set session lock_timeout = '%s'", self::LOCK_WAIT_SECONDS.'s'],
            default => [null, null, null],
        };

        if ($read === null || $set === null) {
            $this->adopt();

            return;
        }

        $original = (string) $connection->scalar($read, useReadPdo: false);
        $connection->statement(sprintf($set, $limit));

        try {
            $this->adopt();
        } finally {
            $connection->statement(sprintf($set, $original));
        }
    }

    private function adopt(): void
    {
        $this->adoptSchema();
        $this->fillChainKeyOnInsert();
        $this->adoptRows();
    }

    private function adoptSchema(): void
    {
        $connection = Schema::getConnection();
        $binaryCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;
        $binary = static fn (ColumnDefinition $column): ColumnDefinition => $binaryCollation === null
            ? $column->nullable()
            : $column->nullable()->collation($binaryCollation);

        $columns = [
            'schema_version' => static fn (Blueprint $table) => $table->unsignedSmallInteger('schema_version')->default(1),
            'request_id' => static fn (Blueprint $table) => $binary($table->string('request_id', 128)),
            'trace_id' => static fn (Blueprint $table) => $binary($table->char('trace_id', 32)),
            'is_erasure_record' => static fn (Blueprint $table) => $table->boolean('is_erasure_record')->default(false),
            'content_hash' => static fn (Blueprint $table) => $binary($table->string('content_hash')),
            'previous_hash' => static fn (Blueprint $table) => $binary($table->string('previous_hash')),
            'chain_key' => static fn (Blueprint $table) => $binary($table->string('chain_key', 64)),
            'personal_digest' => static fn (Blueprint $table) => $binary($table->string('personal_digest')),
            'personal_salt' => static fn (Blueprint $table) => $binary($table->string('personal_salt', 64)),
            'retain_until' => static fn (Blueprint $table) => $table->dateTime('retain_until')->nullable(),
            'anonymised_at' => static fn (Blueprint $table) => $table->dateTime('anonymised_at')->nullable(),
            'chain_position' => static fn (Blueprint $table) => $table->unsignedBigInteger('chain_position')->nullable(),
            'previous_created_at' => static fn (Blueprint $table) => $table->dateTime('previous_created_at')->nullable(),
            // A stored column copies the whole table on MySQL and is refused by SQLite. PostgreSQL
            // cannot index a virtual one.
            'chain_partition' => static fn (Blueprint $table) => $connection->getDriverName() === 'pgsql'
                ? $table->string('chain_partition', 64)->nullable()->storedAs("coalesce(chain_key, '')")
                : $binary($table->string('chain_partition', 64))->virtualAs("coalesce(chain_key, '')"),
        ];

        foreach (['actor_principal_public_id', 'owner_principal_public_id', 'subject_morph_uuid', 'causer_morph_uuid', 'api_key_id', 'api_key_created_by', 'batch_uuid'] as $name) {
            $columns = [$name => static fn (Blueprint $table) => $binary($table->uuid($name)), ...$columns];
        }

        foreach ($columns as $name => $addColumn) {
            if (! Schema::hasColumn(self::TABLE, $name)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $addColumn($table)->instant());
            }
        }

        $indexes = [
            'activity_log_organisation_created_at' => ['organisation_id', 'created_at'],
            'activity_log_log_name_created_at' => ['log_name', 'created_at'],
            'activity_log_chain_key_id' => ['chain_key', 'id'],
            'activity_log_schema_version_id' => ['schema_version', 'id'],
        ];

        foreach (['event', 'request_id', 'trace_id', 'actor_principal_public_id', 'owner_principal_public_id', 'subject_morph_uuid', 'causer_morph_uuid',
            'api_key_id', 'api_key_created_by', 'is_erasure_record', 'content_hash', 'previous_hash', 'batch_uuid', 'retain_until', 'anonymised_at', 'created_at'] as $name) {
            $indexes["activity_log_{$name}_index"] = [$name];
        }

        foreach ($indexes as $name => $indexed) {
            $this->addIndex($name, static fn (Blueprint $table) => $table->index($indexed, $name));
        }

        $this->addIndex('activity_log_chain_position_unique', static fn (Blueprint $table) => $table->unique(['chain_partition', 'chain_position'], 'activity_log_chain_position_unique'));

        // Laravel attaches a concurrently built unique index as a constraint in a second statement. A run stopped in between leaves only the index.
        if ($connection->getDriverName() === 'pgsql' && $connection->scalar("select exists (select from pg_constraint where conrelid = 'activity_log'::regclass and conname = 'activity_log_chain_position_unique')", useReadPdo: false) === false) {
            DB::statement('alter table activity_log add constraint activity_log_chain_position_unique unique using index activity_log_chain_position_unique');
        }

        // The new composite indexes start with the same column.
        foreach (['activity_log_organisation_id_index', 'activity_log_log_name_index'] as $name) {
            if (Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    /** @param Closure(Blueprint): IndexDefinition $define */
    private function addIndex(string $name, Closure $define): void
    {
        $connection = Schema::getConnection();
        // PostgreSQL refuses a concurrent build inside a transaction.
        $isConcurrent = $connection->getDriverName() === 'pgsql' && $connection->transactionLevel() === 0;

        // A concurrent build that was stopped leaves an invalid index with the name.
        if ($isConcurrent && $connection->scalar('select not indisvalid from pg_index where indexrelid = to_regclass(?)', [$name], useReadPdo: false) === true) {
            DB::statement("drop index concurrently {$name}");
        }

        if (! Schema::hasIndex(self::TABLE, $name)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $isConcurrent ? $define($table)->online() : $define($table)->inplace()->lock('none'));
        }
    }

    /** The package always sends chain_key, null for the instance chain, so on MySQL and MariaDB this only affects the previous release. */
    private function fillChainKeyOnInsert(): void
    {
        $connection = Schema::getConnection();

        if ($connection instanceof MySqlConnection) {
            DB::statement('alter table activity_log alter column chain_key set default (lower(organisation_id))');
        } elseif ($connection->getDriverName() === 'pgsql') {
            // Only MySQL and MariaDB accept another column in a default.
            DB::unprepared(<<<'SQL'
                create or replace function activity_log_fill_chain_key() returns trigger language plpgsql as $$
                begin
                    new.chain_key := coalesce(new.chain_key, lower(new.organisation_id));
                    return new;
                end $$;
                create or replace trigger activity_log_fill_chain_key before insert on activity_log
                    for each row execute function activity_log_fill_chain_key();
                SQL);
        } else {
            DB::unprepared(<<<'SQL'
                create trigger if not exists activity_log_fill_chain_key after insert on activity_log
                when new.chain_key is null and new.organisation_id is not null
                begin
                    update activity_log set chain_key = lower(new.organisation_id) where id = new.id;
                end
                SQL);
        }
    }

    /** Also names rows without a log: a purge can apply the saved maximum age only to a named log. */
    private function adoptRows(): void
    {
        DB::table(self::TABLE)->whereNull('content_hash')->whereNull('chain_key')->whereNotNull('organisation_id')
            ->update(['chain_key' => DB::raw('lower(organisation_id)')]);
        DB::table(self::TABLE)->whereNull('content_hash')
            ->where(static fn (Builder $unnamed) => $unnamed->whereNull('log_name')->orWhereRaw("trim(log_name) = ''"))
            ->update(['log_name' => 'default']);
    }

    /** Keeps the added columns: the previous release ignores them, and dropping them could lose legal holds. */
    public function down(): void {}
};
