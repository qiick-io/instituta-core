<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users baseline (fleet profile columns folded in before the first stable release).
 *
 * public_id is the UUID v7 exposed outside the database; internal id stays bigint.
 * username is nullable, unique and stored lowercase. password is nullable for SSO/passwordless.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        Schema::create('users', function (Blueprint $table) use ($driver): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('first_name')->default('User');
            $table->string('last_name')->nullable();
            $table->string('username')->nullable()->unique();
            // Users standard: stored lower-case and trimmed (NormalisesUserEmailTrait) and unique
            // case-insensitively: `_ci` collation on MySQL and MariaDB, NOCASE on SQLite, the
            // lower(email) index below on PostgreSQL.
            $emailColumn = $table->string('email')->unique();

            if ($driver === 'sqlite') {
                $emailColumn->collation('nocase');
            }
            $table->dateTime('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->dateTime('two_factor_confirmed_at')->nullable();
            $table->string('locale')->default('en');
            $table->string('timezone')->default('UTC');
            $table->boolean('notification_sound_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_login_at')->nullable();
            $table->string('last_login_ip')->nullable();
            $table->rememberToken();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->softDeletesDatetime();
        });

        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
        }

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->dateTime('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index()->constrained('users')->cascadeOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
