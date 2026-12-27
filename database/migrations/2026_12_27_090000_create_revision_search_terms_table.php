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
        // MySQL commits each CREATE, index and foreign key on its own. up() runs only while this migration is
        // unrecorded, so a table found here is what an interrupted run left behind: rebuild it. Both tables
        // hold derived words that index-revision-search writes again.
        Schema::dropIfExists('revision_search_marks');
        Schema::dropIfExists('revision_search_terms');
        Schema::create('revision_search_terms', function (Blueprint $table): void {
            $term = $table->string('term', 64);
            $collation = ['mysql' => 'utf8mb4_bin', 'mariadb' => 'utf8mb4_bin', 'pgsql' => 'C'][DB::getDriverName()] ?? null;
            if ($collation !== null) {
                $term->collation($collation);
            }
            $table->foreignUuid('item_revision_id')->index()->constrained('item_revisions')->cascadeOnDelete();
            $table->primary(['term', 'item_revision_id']);
        });

        // A revision's words are complete only when its mark exists. Unmarked revisions, from a failed
        // write, an older release or before the backfill, are scanned by pinned search.
        Schema::create('revision_search_marks', function (Blueprint $table): void {
            $table->foreignUuid('item_revision_id')->primary()->constrained('item_revisions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_search_marks');
        Schema::dropIfExists('revision_search_terms');
    }
};
