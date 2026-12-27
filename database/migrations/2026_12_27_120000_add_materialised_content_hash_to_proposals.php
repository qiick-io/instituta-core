<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Resumable: a retry after an interrupted MySQL run finds the column already committed. */
    public function up(): void
    {
        if (Schema::hasColumn('proposals', 'materialised_content_hash')) {
            return;
        }
        Schema::table('proposals', function (Blueprint $table): void {
            $table->char('materialised_content_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropColumn('materialised_content_hash');
        });
    }
};
