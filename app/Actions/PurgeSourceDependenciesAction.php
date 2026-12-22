<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ItemRevision;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/**
 * Clear restricted dependencies during explicit source erasure. The caller locks the source
 * in its transaction and removes live items and search rows before deleting the source.
 */
final class PurgeSourceDependenciesAction
{
    public function execute(Source $source): void
    {
        WithdrawUnsupportedGapDraftsAction::afterRemoval();
        Proposal::query()->where('source_id', $source->id)->delete();
        // A batch is an index of this source's proposals and may retain their author and replay identifiers.
        DB::table('proposal_batches')->where('source_id', $source->id)->delete();

        DB::table('source_record_subjects')->where('source_id', $source->id)->delete();
        ItemRevision::query()->where('source_id', $source->id)->delete();
        // MySQL checks these self-references while deleting the record rows.
        DB::table('source_external_records')->where('source_id', $source->id)->update([
            'parent_record_id' => null,
            'thread_record_id' => null,
        ]);

        DB::table('connector_sync_work')->where('source_id', $source->id)->delete();
        DB::table('connector_channels')->where('source_id', $source->id)->delete();
        DB::table('source_sync_cursors')->where('source_id', $source->id)->delete();
    }
}
