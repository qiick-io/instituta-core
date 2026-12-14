<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Give the existing settings store the package schema while retaining every row and its key. */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->transaction($this->expand(...));

            return;
        }

        $this->expand();
    }

    private function expand(): void
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        $organisationIdText = match ($driver) {
            'pgsql' => 'organisation_id::text',
            'mysql', 'mariadb' => 'CAST(organisation_id AS CHAR(36))',
            default => 'organisation_id',
        };
        $organisationKey = "COALESCE({$organisationIdText}, '')";
        $collation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        $existingColumns = Schema::getColumnListing('settings');

        Schema::table('settings', function (Blueprint $table) use ($driver, $organisationKey, $collation, $existingColumns): void {
            $table->uuid('organisation_id')->nullable();
            $table->string('encryption', 255)->nullable();
            $table->smallInteger('value_version')->default(1);
            $table->unsignedInteger('revision')->default(1);
            $table->json('metadata')->nullable();
            $table->string('updated_by', 36)->nullable();
            $key = $table->string('organisation_key', 36)->nullable($driver !== 'pgsql');

            if ($collation !== null) {
                $key->collation($collation);
            }

            if ($driver === 'sqlite') {
                // SQLite can add a virtual column to a populated table. The change below rebuilds it as stored.
                $key->virtualAs($organisationKey);
            } else {
                $key->storedAs($organisationKey);
            }

            // MySQL commits DDL separately. A retry continues after any columns already added.
            foreach ($existingColumns as $column) {
                $table->removeColumn($column);
            }
        });

        $timestamp = now();
        DB::table('settings')->whereNull('created_at')->update(['created_at' => $timestamp]);
        DB::table('settings')->whereNull('updated_at')->update(['updated_at' => $timestamp]);

        Schema::table('settings', function (Blueprint $table) use ($driver, $organisationKey, $collation): void {
            $scopeId = $table->string('scope_id', 64)->default('')->change();
            $table->dateTime('created_at')->change();
            $table->dateTime('updated_at')->change();

            if ($collation !== null) {
                $scopeId->collation($collation);
                $table->string('scope', 32)->collation($collation)->change();
                $table->string('group', 64)->collation($collation)->change();
                $table->string('key', 191)->collation($collation)->change();
            }

            if ($driver === 'sqlite') {
                $table->string('organisation_key', 36)->nullable()->storedAs($organisationKey)->change();
            }
        });

        foreach (['organisation_id', 'updated_by'] as $column) {
            if (! Schema::hasIndex('settings', [$column])) {
                Schema::table('settings', static fn (Blueprint $table) => $table->index($column));
            }
        }

        $organisationScope = ['scope', 'scope_id', 'organisation_key', 'group', 'key'];

        if (! Schema::hasIndex('settings', $organisationScope, 'unique')) {
            Schema::table('settings', static function (Blueprint $table) use ($organisationScope): void {
                // Keep the original constraint for the setup writer and the previous build.
                $table->unique($organisationScope, 'settings_organisation_scope_unique');
            });
        }

        if (! Schema::hasTable('settings_write_locks')) {
            Schema::create('settings_write_locks', static function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
            });
        }
    }

    /** Restore the old writer's timestamp contract while preserving the added columns and data. */
    public function down(): void
    {
        Schema::table('settings', static function (Blueprint $table): void {
            $table->dateTime('created_at')->nullable()->change();
            $table->dateTime('updated_at')->nullable()->change();
        });
    }
};
