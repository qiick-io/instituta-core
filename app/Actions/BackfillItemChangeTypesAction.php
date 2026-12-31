<?php

declare(strict_types=1);

namespace App\Actions;

use Illuminate\Support\Facades\DB;

/** Fills item_changes.type from live items or historical revisions when the column is null. */
final readonly class BackfillItemChangeTypesAction
{
    public function execute(): void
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
}
