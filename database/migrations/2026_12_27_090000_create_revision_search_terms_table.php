<?php

declare(strict_types=1);

use App\Services\ResumableSchemaService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pinned search narrows immutable revisions by word prefix before ranking them in PHP.
     * A binary collation keeps prefix ranges in code point order on every engine.
     * A table left by an interrupted run keeps its rows and gets only what it is missing.
     */
    public function up(): void
    {
        $schema = app(ResumableSchemaService::class);
        $isRepairing = Schema::hasTable('revision_search_terms') || Schema::hasTable('revision_search_marks');
        if (! Schema::hasTable('revision_search_terms')) {
            Schema::create('revision_search_terms', function (Blueprint $table): void {
                $this->term($table);
                $table->foreignUuid('item_revision_id')->index()->constrained('item_revisions')->cascadeOnDelete();
                $table->primary(['term', 'item_revision_id']);
            });
        }
        $schema->column('revision_search_terms', 'term', fn (Blueprint $table) => $this->term($table));
        $schema->column('revision_search_terms', 'item_revision_id', static fn (Blueprint $table) => $table->uuid('item_revision_id'));
        $schema->index('revision_search_terms', ['item_revision_id']);
        $schema->cascadingForeign('revision_search_terms', 'item_revision_id', 'item_revisions');
        $schema->primary('revision_search_terms', ['term', 'item_revision_id']);

        // A revision's words are complete only when its mark exists. Unmarked revisions, from a failed
        // write, an older release or before the backfill, are scanned by pinned search.
        if (! Schema::hasTable('revision_search_marks')) {
            Schema::create('revision_search_marks', function (Blueprint $table): void {
                $table->foreignUuid('item_revision_id')->primary()->constrained('item_revisions')->cascadeOnDelete();
            });
        }
        $schema->column('revision_search_marks', 'item_revision_id', static fn (Blueprint $table) => $table->uuid('item_revision_id'));
        $schema->primary('revision_search_marks', ['item_revision_id']);
        $schema->cascadingForeign('revision_search_marks', 'item_revision_id', 'item_revisions');

        // A mark says a revision's words are complete. One without words would hide that revision from pinned
        // search for good, so drop it: index-revision-search indexes and marks the revision again.
        if ($isRepairing) {
            DB::table('revision_search_marks')->whereNotExists(static fn (Builder $terms) => $terms->select(DB::raw(1))
                ->from('revision_search_terms')->whereColumn('revision_search_terms.item_revision_id', 'revision_search_marks.item_revision_id'))
                ->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_search_marks');
        Schema::dropIfExists('revision_search_terms');
    }

    private function term(Blueprint $table): void
    {
        $term = $table->string('term', 64);
        $collation = ['mysql' => 'utf8mb4_bin', 'mariadb' => 'utf8mb4_bin', 'pgsql' => 'C'][DB::getDriverName()] ?? null;
        if ($collation !== null) {
            $term->collation($collation);
        }
    }
};
