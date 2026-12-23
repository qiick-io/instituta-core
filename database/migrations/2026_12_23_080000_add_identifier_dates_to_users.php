<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Since when each account has its email and username, so an export leaves out what concerns an
 * earlier holder. Older activity cannot prove that date, because the entry of the last change may
 * have been purged, so every existing account starts at this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['email', 'username'] as $field) {
            // MySQL commits each column on its own, so a repeated run finds the first one.
            if (! Schema::hasColumn('users', "{$field}_set_at")) {
                Schema::table('users', static fn (Blueprint $table) => $table->dateTime("{$field}_set_at")->nullable()->instant());
            }
        }

        $this->dateAccountsOfThePreviousRelease();

        foreach (['email', 'username'] as $field) {
            DB::table('users')->whereNull('deleted_at')->whereNotNull($field)->whereNull("{$field}_set_at")
                ->update(["{$field}_set_at" => now('UTC')]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('drop trigger if exists users_fill_identifier_dates');
        }

        foreach (['email_set_at', 'username_set_at'] as $column) {
            Schema::table('users', static fn (Blueprint $table) => $table->dropColumn($column));
        }
    }

    /** The default is UTC like every stored date, whatever the time zone of the session. */
    private function dateAccountsOfThePreviousRelease(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite cannot add such a default without rebuilding the table.
            DB::unprepared(<<<'SQL'
                create trigger if not exists users_fill_identifier_dates after insert on users
                when new.email_set_at is null
                begin
                    update users set email_set_at = current_timestamp,
                        username_set_at = case when new.username is null then null else current_timestamp end
                    where id = new.id;
                end
                SQL);

            return;
        }

        // On PostgreSQL, now() is the start of the transaction, which can be before the account got its email.
        $utcNow = DB::getDriverName() === 'pgsql' ? "(clock_timestamp() at time zone 'utc')" : '(utc_timestamp())';

        foreach (['email_set_at', 'username_set_at'] as $column) {
            DB::statement("alter table users alter column {$column} set default {$utcNow}");
        }
    }
};
