<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection instanceof MySqlConnection && ! $connection->isMaria()) {
            // Both fields start NULL. Add them instantly and keep the erasure cascades using online DDL.
            if (! Schema::hasColumn('item_sections', 'lesson_revision_id')) {
                $connection->statement('ALTER TABLE item_sections ADD COLUMN lesson_revision_id CHAR(36) NULL, ADD COLUMN agent_lesson_id CHAR(36) NULL, ALGORITHM=INSTANT');
            }

            // This ALTER is atomic. If it fails, a retry can reuse the nullable columns above.
            if (! Schema::hasIndex('item_sections', 'item_sections_lesson_revision_id_unique')) {
                $foreignKeyChecks = (int) $connection->scalar('SELECT @@SESSION.foreign_key_checks', [], false);
                $connection->statement('SET SESSION foreign_key_checks = 0');
                try {
                    // The new columns contain no references to validate. Do not let MySQL fall back to COPY.
                    $connection->statement(<<<'SQL'
                        ALTER TABLE item_sections
                            ADD UNIQUE INDEX item_sections_lesson_revision_id_unique (lesson_revision_id),
                            ADD INDEX item_sections_agent_lesson_id_index (agent_lesson_id),
                            ADD CONSTRAINT item_sections_lesson_revision_id_foreign FOREIGN KEY (lesson_revision_id) REFERENCES item_revisions (id) ON DELETE CASCADE,
                            ADD CONSTRAINT item_sections_agent_lesson_id_foreign FOREIGN KEY (agent_lesson_id) REFERENCES agent_lessons (id) ON DELETE CASCADE,
                            ALGORITHM=INPLACE, LOCK=NONE
                        SQL);
                } finally {
                    $connection->statement('SET SESSION foreign_key_checks = '.$foreignKeyChecks);
                }
            }

            return;
        }

        if ($connection->getDriverName() === 'sqlite') {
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
        $connection = DB::connection();
        if ($connection instanceof MySqlConnection && ! $connection->isMaria()) {
            if (Schema::hasIndex('item_sections', 'item_sections_lesson_revision_id_unique')) {
                $connection->statement(<<<'SQL'
                    ALTER TABLE item_sections
                        DROP FOREIGN KEY item_sections_lesson_revision_id_foreign,
                        DROP FOREIGN KEY item_sections_agent_lesson_id_foreign,
                        DROP INDEX item_sections_lesson_revision_id_unique,
                        DROP INDEX item_sections_agent_lesson_id_index,
                        ALGORITHM=INPLACE, LOCK=NONE
                    SQL);
            }

            $connection->statement('ALTER TABLE item_sections DROP COLUMN lesson_revision_id, DROP COLUMN agent_lesson_id, ALGORITHM=INSTANT');

            return;
        }

        $isSqlite = $connection->getDriverName() === 'sqlite';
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
