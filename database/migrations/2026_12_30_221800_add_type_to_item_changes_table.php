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
    public function up(): void
    {
        Schema::table('item_changes', function (Blueprint $table): void {
            $table->string('type', 32)->nullable()->after('area');
            $table->index(['organisation_id', 'type', 'id']);
        });

        DB::statement('UPDATE item_changes SET type = (SELECT type FROM items WHERE items.id = item_changes.item_id) WHERE type IS NULL');

        DB::statement('DROP VIEW IF EXISTS published_item_changes');
        DB::statement('CREATE VIEW published_item_changes AS
            SELECT item_changes.* FROM item_changes
            LEFT JOIN vault_versions ON vault_versions.id = item_changes.vault_version_id
            WHERE item_changes.vault_version_id IS NULL OR vault_versions.sequence IS NOT NULL');

        (new BrainPerimeterViewsService)->create(withSourceMoves: true);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS published_item_changes');
        Schema::table('item_changes', function (Blueprint $table): void {
            $table->dropIndex(['organisation_id', 'type', 'id']);
            $table->dropColumn('type');
        });

        DB::statement('CREATE VIEW published_item_changes AS
            SELECT item_changes.* FROM item_changes
            LEFT JOIN vault_versions ON vault_versions.id = item_changes.vault_version_id
            WHERE item_changes.vault_version_id IS NULL OR vault_versions.sequence IS NOT NULL');

        (new BrainPerimeterViewsService)->create(withSourceMoves: true);
    }
};
