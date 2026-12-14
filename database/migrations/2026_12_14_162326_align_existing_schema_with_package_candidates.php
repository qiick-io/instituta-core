<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Adopt the RC column contracts while retaining stored credentials, directory records and deliveries. */
return new class extends Migration
{
    public function up(): void
    {
        $this->runSafely($this->alignColumns(...));
    }

    /** @param Closure(): void $update */
    private function runSafely(Closure $update): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() !== 'sqlite') {
            $update();

            return;
        }

        // SQLite rebuilds these tables. Keep incoming foreign keys and views attached to
        // their original names while Laravel swaps the rebuilt tables into place.
        $wasLegacyAlterEnabled = (bool) $connection->scalar('PRAGMA legacy_alter_table');
        $connection->statement('PRAGMA legacy_alter_table = ON');

        try {
            Schema::withoutForeignKeyConstraints(fn () => $connection->transaction($update));
        } finally {
            $connection->statement('PRAGMA legacy_alter_table = '.($wasLegacyAlterEnabled ? 'ON' : 'OFF'));
        }
    }

    private function alignColumns(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            $table->unsignedSmallInteger('token_version')->change();
            $table->string('hash_algorithm', 64)->change();
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            foreach (['principals', 'user_groups'] as $directoryTable) {
                Schema::table($directoryTable, static function (Blueprint $table): void {
                    $table->string('source', 96)->nullable()->collation('C')->change();
                    $table->string('external_id')->nullable()->collation('C')->change();
                });
            }

            Schema::table('user_group_user', static function (Blueprint $table): void {
                $table->string('source', 96)->nullable()->collation('C')->change();
            });
        }

        if (Schema::hasTable('webhook_endpoint_secrets')) {
            Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
                $table->string('scheme', 64)->default('v1')->change();
                $table->text('key_ref')->nullable()->change();
            });
        }

        if (Schema::hasTable('webhook_delivery_attempts')) {
            Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
                $table->text('signature_schemes')->change();
            });
        }
    }

    /** Restore the old writer's defaults without narrowing any columns or discarding rows. */
    public function down(): void
    {
        $this->runSafely(static function (): void {
            Schema::table('api_keys', static function (Blueprint $table): void {
                $table->unsignedSmallInteger('token_version')->default(1)->change();
                $table->string('hash_algorithm', 64)->default('sha256')->change();
            });
        });
    }
};
