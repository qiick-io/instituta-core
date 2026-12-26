<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The grant that took over when the same person approved the same connected app again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            // No foreign key: SQLite would rebuild the table to add one. A missing key counts as no replacement.
            $table->uuid('replaced_by_api_key_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            $table->dropIndex(['replaced_by_api_key_id']);
            $table->dropColumn('replaced_by_api_key_id');
        });
    }
};
