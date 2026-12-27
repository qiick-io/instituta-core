<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pinned search narrows immutable revisions by word prefix before ranking them in PHP.
     * A binary collation keeps prefix ranges in code point order on every engine.
     */
    public function up(): void
    {
        Schema::create('revision_search_terms', function (Blueprint $table): void {
            $term = $table->string('term', 64);
            $collation = ['mysql' => 'utf8mb4_bin', 'mariadb' => 'utf8mb4_bin', 'pgsql' => 'C'][DB::getDriverName()] ?? null;
            if ($collation !== null) {
                $term->collation($collation);
            }
            $table->foreignUuid('item_revision_id')->index()->constrained('item_revisions')->cascadeOnDelete();
            $table->primary(['term', 'item_revision_id']);
        });

        Schema::create('revision_search_index_status', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('ready')->default(false);
            $table->uuid('last_revision_id')->nullable();
        });

        // Existing revisions wait for instituta:index-revision-search. Until then pinned search scans them.
        DB::table('revision_search_index_status')->insert(['id' => 1, 'ready' => ! DB::table('item_revisions')->exists()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_search_index_status');
        Schema::dropIfExists('revision_search_terms');
    }
};
