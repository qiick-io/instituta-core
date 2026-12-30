<?php

declare(strict_types=1);

use App\Services\Authorization\BrainPerimeterViewsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets the change feed filter by item type without joining removed tombstones (#228).
 */
return new class extends Migration
{
    private const string PUBLISHED_ITEM_CHANGES_VIEW = <<<'SQL'
CREATE VIEW published_item_changes AS
SELECT item_changes.* FROM item_changes
LEFT JOIN vault_versions ON vault_versions.id = item_changes.vault_version_id
WHERE item_changes.vault_version_id IS NULL OR vault_versions.sequence IS NOT NULL
SQL;

    public function up(): void
    {
        Schema::table('item_changes', function (Blueprint $table): void {
            $table->string('type', 32)->nullable()->after('area');
            $table->index(['organisation_id', 'type', 'id']);
        });

        $this->backfillTypes();
        $this->refreshPublishedItemChangesView();
    }

    public function down(): void
    {
        $this->refreshPublishedItemChangesViewBeforeColumnDrop();

        Schema::table('item_changes', function (Blueprint $table): void {
            $table->dropIndex(['organisation_id', 'type', 'id']);
            $table->dropColumn('type');
        });

        $this->refreshPublishedItemChangesView();
    }

    private function backfillTypes(): void
    {
        DB::statement('UPDATE item_changes SET type = (SELECT type FROM items WHERE items.id = item_changes.item_id) WHERE type IS NULL');

        DB::statement('UPDATE item_changes SET type = (
            SELECT item_revisions.type FROM item_revisions
            WHERE item_revisions.id = COALESCE(item_changes.to_revision_id, item_changes.from_revision_id)
        ) WHERE type IS NULL AND COALESCE(item_changes.to_revision_id, item_changes.from_revision_id) IS NOT NULL');

        DB::statement('UPDATE item_changes SET type = (
            SELECT item_revisions.type FROM item_revisions
            WHERE item_revisions.item_id = item_changes.item_id
            ORDER BY item_revisions.created_at DESC LIMIT 1
        ) WHERE type IS NULL');
    }

    private function refreshPublishedItemChangesView(): void
    {
        (new BrainPerimeterViewsService)->drop();
        DB::statement('DROP VIEW IF EXISTS published_item_changes');
        DB::statement(self::PUBLISHED_ITEM_CHANGES_VIEW);
        (new BrainPerimeterViewsService)->create(withSourceMoves: true);
    }

    /** Drop dependents before removing the column so the recreated view matches the slimmer table. */
    private function refreshPublishedItemChangesViewBeforeColumnDrop(): void
    {
        (new BrainPerimeterViewsService)->drop();
        DB::statement('DROP VIEW IF EXISTS published_item_changes');
    }
};
