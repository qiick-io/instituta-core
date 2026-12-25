<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The table of qiick/laravel-settings that holds the revision of each settings group, so that writers
 * lock one row by primary key. Existing groups need no backfill: their next write creates the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        // Case-exact and without padding, like the same columns of `settings`.
        $collation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::create('settings_group_revisions', static function (Blueprint $table) use ($collation): void {
            if ($collation !== null) {
                $table->charset('utf8mb4');
                $table->collation($collation);
            }

            $table->string('scope', 32);
            $table->string('scope_id', 64)->default('');
            $table->string('organisation_key', 36)->default('');
            $table->string('group', 64);
            $table->unsignedInteger('revision')->default(0);
            $table->primary(['scope', 'scope_id', 'organisation_key', 'group'], 'settings_group_revisions_primary');
            $table->index('organisation_key', 'settings_group_revisions_organisation_key_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_group_revisions');
    }
};
