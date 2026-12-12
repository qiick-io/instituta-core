<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * User groups (#258): named sets of users that carry Spatie roles, so members inherit the
 * roles' permissions on top of their direct roles. Groups are soft-deleted; a trashed group
 * grants nothing. Brain access and grant linkage are folded in before the first stable release.
 * The pivots key on their pair with a primary key, not a unique index: managed MySQL
 * (sql_require_primary_key) refuses a table without one.
 *
 * Shared group shape with an organisation FK and an exact installation/organisation boundary.
 * https://github.com/qiick-io/laravel-access/blob/f82c14a297fdae8df800b8a65cdea604a7026bc3/database/migrations/groups/2026_11_22_120000_create_user_groups_tables.php
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        $uuidAsText = static fn (string $column): string => match ($connection->getDriverName()) {
            'pgsql' => "{$column}::text",
            'mysql', 'mariadb' => "CAST({$column} AS CHAR(36))",
            default => $column,
        };
        $externalIdCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::create('user_groups', function (Blueprint $table) use ($uuidAsText, $externalIdCollation): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Null + is_instance=true: instance-wide groups (super-admin). Org groups always have an organisation_id.
            // Group deletion goes through the guarded lifecycle. MySQL also disallows a cascade on this generated-key source column.
            $table->foreignUuid('organisation_id')->nullable()->constrained('organisations');
            $table->boolean('is_instance')->default(false);
            $table->string('name');
            $table->string('description', 1000)->nullable();
            $table->json('metadata')->nullable();
            $source = $table->string('source', 96)->nullable();

            if ($externalIdCollation !== null) {
                $source->collation($externalIdCollation);
            }

            $table->uuid('source_connection_public_id')->nullable();
            $externalId = $table->string('external_id')->nullable();

            if ($externalIdCollation !== null) {
                $externalId->collation($externalIdCollation);
            }

            $table->datetimes();
            $table->softDeletesDatetime();
            $table->string('organisation_key', 36)->storedAs("COALESCE({$uuidAsText('organisation_id')}, '')");
            $table->string('source_connection_key', 36)->storedAs("COALESCE({$uuidAsText('source_connection_public_id')}, '')");
            $table->string('deletion_key', 36)->storedAs("CASE WHEN deleted_at IS NULL THEN '' ELSE {$uuidAsText('public_id')} END");

            $table->index(['organisation_id', 'is_instance']);
            $table->unique(['organisation_key', 'name', 'deletion_key'], 'user_groups_organisation_name_unique');
            $table->unique(['organisation_key', 'source', 'source_connection_key', 'external_id', 'deletion_key'], 'user_groups_organisation_source_external_unique');
        });

        $this->enforceInstanceOrganisationXor();

        Schema::create('user_group_user', function (Blueprint $table) use ($externalIdCollation): void {
            $table->foreignId('user_group_id')->constrained('user_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable()->index();
            $source = $table->string('source', 96)->nullable();

            if ($externalIdCollation !== null) {
                $source->collation($externalIdCollation);
            }

            $table->foreignId('granted_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->datetimes();

            $table->primary(['user_group_id', 'user_id']);
        });

        Schema::create('user_group_role', function (Blueprint $table): void {
            $table->foreignId('user_group_id')->constrained('user_groups')->cascadeOnDelete();
            $table->unsignedBigInteger('role_id')->index();
            $table->datetimes();

            $table->primary(['user_group_id', 'role_id']);

            $table->foreign('role_id')
                ->references('id')
                ->on(config('permission.table_names.roles', 'roles'))
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_group_role');
        Schema::dropIfExists('user_group_user');
        Schema::dropIfExists('user_groups');
    }

    /**
     * Instance groups: is_instance=true and organisation_id NULL.
     * Organisation groups: is_instance=false and organisation_id NOT NULL.
     *
     * SQLite cannot add a check after CREATE, so guard both write operations with triggers.
     * MySQL / MariaDB / PostgreSQL use ALTER TABLE … ADD CONSTRAINT.
     */
    private function enforceInstanceOrganisationXor(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $check = match ($driver) {
            'pgsql' => '(is_instance = TRUE AND organisation_id IS NULL) OR (is_instance = FALSE AND organisation_id IS NOT NULL)',
            default => '(is_instance = 1 AND organisation_id IS NULL) OR (is_instance = 0 AND organisation_id IS NOT NULL)',
        };

        if ($driver === 'sqlite') {
            $newRowCheck = '(NEW.is_instance = 1 AND NEW.organisation_id IS NULL) OR (NEW.is_instance = 0 AND NEW.organisation_id IS NOT NULL)';

            foreach (['insert', 'update'] as $operation) {
                DB::statement("CREATE TRIGGER user_groups_instance_organisation_{$operation} BEFORE {$operation} ON user_groups WHEN NOT ({$newRowCheck}) BEGIN SELECT RAISE(ABORT, 'Invalid group boundary'); END");
            }

            return;
        }

        DB::statement(
            "ALTER TABLE user_groups ADD CONSTRAINT user_groups_instance_organisation_xor_check CHECK ({$check})",
        );
    }
};
