<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Schema;

/**
 * laravel-audit stores descriptions of any length, and `audit:check` fails on MySQL and MariaDB while
 * the column is TEXT. Instituta owns this table and does not load the package's migrations, so it
 * runs that one here. The copy of the table blocks every writer until it ends.
 */
return new class extends Migration
{
    private const int LOCK_WAIT_SECONDS = 5;

    public function up(): void
    {
        $connection = Schema::getConnection();

        if (! $connection instanceof MySqlConnection) {
            return;
        }

        // Give up instead of queueing every writer behind a table lock that does not come.
        $original = (int) $connection->scalar('select @@session.lock_wait_timeout', useReadPdo: false);
        $connection->statement('set session lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);

        try {
            (require base_path('vendor/qiick/laravel-audit/database/migrations/2026_12_23_000000_widen_activity_log_description.php'))->up();
        } finally {
            $connection->statement("set session lock_wait_timeout = {$original}");
        }
    }

    public function down(): void
    {
        // Narrowing would cut stored entries. An earlier release works with the wider column.
    }
};
