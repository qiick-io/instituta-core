<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL and MariaDB TEXT stops at 65,535 bytes, less than laravel-audit writes. Copies the table once
 * and blocks its writers meanwhile. The other databases have no such limit.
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

        $description = array_column(Schema::getColumns('activity_log'), null, 'name')['description'];

        if (in_array($description['type_name'], ['mediumtext', 'longtext'], true)) {
            return;
        }

        // Gives up on a busy table, instead of queueing every writer behind it.
        $lockWait = (int) $connection->scalar('select @@session.lock_wait_timeout', useReadPdo: false);
        $connection->statement('set session lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);

        try {
            // A change resets every attribute it does not repeat.
            Schema::table('activity_log', static fn (Blueprint $table) => $table->mediumText('description')
                ->nullable($description['nullable'])
                ->collation((string) $description['collation'])
                ->comment((string) $description['comment'])
                ->change());
        } finally {
            $connection->statement("set session lock_wait_timeout = {$lockWait}");
        }
    }

    /** Keeps the wider column: the previous release works with it, and narrowing it would cut entries off. */
    public function down(): void {}
};
