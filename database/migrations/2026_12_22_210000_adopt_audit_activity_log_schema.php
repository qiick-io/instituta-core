<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the laravel-audit columns and indexes to the existing activity log and keeps every row.
 * Each step checks what is already there, because MySQL commits every schema change on its own.
 */
return new class extends Migration
{
    private const string TABLE = 'activity_log';

    public function up(): void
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
            // SQLite cannot add a stored generated column to an existing table.
            'chain_partition' => static fn (Blueprint $table) => $connection->getDriverName() === 'sqlite'
                ? $table->string('chain_partition', 64)->nullable()->virtualAs("coalesce(chain_key, '')")
                : $binary($table->string('chain_partition', 64))->storedAs("coalesce(chain_key, '')"),
        ];

        foreach (['actor_principal_public_id', 'owner_principal_public_id', 'subject_morph_uuid', 'causer_morph_uuid', 'api_key_id', 'api_key_created_by', 'batch_uuid'] as $name) {
            $columns = [$name => static fn (Blueprint $table) => $binary($table->uuid($name)), ...$columns];
        }

        foreach ($columns as $name => $addColumn) {
            if (! Schema::hasColumn(self::TABLE, $name)) {
                Schema::table(self::TABLE, static function (Blueprint $table) use ($addColumn): void {
                    $addColumn($table);
                });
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
            if (! Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $table->index($indexed, $name));
            }
        }

        if (! Schema::hasIndex(self::TABLE, 'activity_log_chain_position_unique')) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->unique(['chain_partition', 'chain_position'], 'activity_log_chain_position_unique'));
        }

        // The new composite indexes start with the same column.
        foreach (['activity_log_organisation_id_index', 'activity_log_log_name_index'] as $name) {
            if (Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    /** Keeps the added columns: the previous release ignores them, and dropping them could lose legal holds. */
    public function down(): void {}
};
