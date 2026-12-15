<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sources', static function (Blueprint $table): void {
            $table->uuid('scope_rewrite_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('sources')->whereNotNull('scope_rewrite_id')->exists()) {
            throw new RuntimeException('Complete queued source moves before rolling back their perimeter guard.');
        }

        Schema::table('sources', static function (Blueprint $table): void {
            $table->dropColumn('scope_rewrite_id');
        });
    }
};
