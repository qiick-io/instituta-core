<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Keeps the need for separate email verification across password broker requests. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_email_verification_required_for_recovery')) {
            Schema::table('users', static fn (Blueprint $table) => $table->boolean('is_email_verification_required_for_recovery')->default(false));
        }

        // Historical timestamps cannot prove that an unverified address is still the first one.
        DB::table('users')->whereNull('deleted_at')->whereNull('email_verified_at')
            ->update(['is_email_verification_required_for_recovery' => true]);
    }

    public function down(): void
    {
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('is_email_verification_required_for_recovery'));
    }
};
