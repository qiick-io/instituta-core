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
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite supports inline nullable references. Avoid rebuilding the parent of section_embeddings.
            DB::statement('ALTER TABLE item_sections ADD COLUMN lesson_revision_id CHAR(36) REFERENCES item_revisions(id) ON DELETE CASCADE');
            DB::statement('ALTER TABLE item_sections ADD COLUMN agent_lesson_id CHAR(36) REFERENCES agent_lessons(id) ON DELETE CASCADE');
            Schema::table('item_sections', function (Blueprint $table): void {
                $table->unique('lesson_revision_id');
                $table->index('agent_lesson_id');
            });

            return;
        }

        Schema::table('item_sections', function (Blueprint $table): void {
            $table->foreignUuid('lesson_revision_id')->nullable()->unique()->constrained('item_revisions')->cascadeOnDelete();
            $table->foreignUuid('agent_lesson_id')->nullable()->index()->constrained('agent_lessons')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Only the pilot's backing rows and their vectors belong to this migration.
        DB::table('item_sections')->whereNotNull('lesson_revision_id')->delete();
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        Schema::table('item_sections', function (Blueprint $table) use ($isSqlite): void {
            if (! $isSqlite) {
                $table->dropForeign(['lesson_revision_id']);
                $table->dropForeign(['agent_lesson_id']);
            }
            $table->dropUnique(['lesson_revision_id']);
            $table->dropIndex(['agent_lesson_id']);
            $table->dropColumn(['lesson_revision_id', 'agent_lesson_id']);
        });
    }
};
