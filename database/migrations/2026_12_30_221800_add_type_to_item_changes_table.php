<?php

declare(strict_types=1);

use App\Actions\BackfillItemChangeTypesAction;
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
    private const string TYPE_INDEX = 'item_changes_organisation_id_type_id_index';

    private const string PUBLISHED_ITEM_CHANGES_VIEW = <<<'SQL'
CREATE VIEW published_item_changes AS
SELECT item_changes.* FROM item_changes
LEFT JOIN vault_versions ON vault_versions.id = item_changes.vault_version_id
WHERE item_changes.vault_version_id IS NULL OR vault_versions.sequence IS NOT NULL
SQL;

    public function up(): void
    {
        if (! Schema::hasColumn('item_changes', 'type')) {
            Schema::table('item_changes', function (Blueprint $table): void {
                $table->string('type', 32)->nullable()->after('area');
            });
        }

        if (! Schema::hasIndex('item_changes', self::TYPE_INDEX)) {
            Schema::table('item_changes', function (Blueprint $table): void {
                $table->index(['organisation_id', 'type', 'id'], self::TYPE_INDEX);
            });
        }

        (new BackfillItemChangeTypesAction)->execute();
        $this->refreshPublishedItemChangesView();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('item_changes', 'type')) {
            return;
        }

        $this->refreshPublishedItemChangesViewBeforeColumnDrop();

        Schema::table('item_changes', function (Blueprint $table): void {
            if (Schema::hasIndex('item_changes', self::TYPE_INDEX)) {
                $table->dropIndex(self::TYPE_INDEX);
            }
            $table->dropColumn('type');
        });

        $this->refreshPublishedItemChangesView();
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
