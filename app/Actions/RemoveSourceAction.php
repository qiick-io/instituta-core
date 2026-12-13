<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainAssetStorageService;
use App\Services\LocalSourceSnapshotService;
use App\Services\SearchIndexWriterService;
use Illuminate\Support\Facades\DB;

/**
 * Removes a source and everything indexed from it (#201). The brain repository itself is never
 * touched: Instituta only reads it. Restricted dependencies are explicitly purged.
 * Search rows are removed before live items because the SQLite FTS table has no foreign key.
 *
 * @side-effect Deletes index rows and search rows; logs `source.removed`.
 */
final class RemoveSourceAction
{
    public function __construct(
        private readonly SearchIndexWriterService $searchIndex = new SearchIndexWriterService,
        private readonly PurgeSourceDependenciesAction $purgeDependencies = new PurgeSourceDependenciesAction,
    ) {}

    public function execute(Source $source, ?User $actor = null): void
    {
        DB::transaction(function () use ($source, $actor): void {
            $source = Source::query()->lockForUpdate()->findOrFail($source->id);
            abort_if($source->getRawOriginal('provider') === SourceProviderEnum::Native->value, 403);
            /** @var list<string> $itemIds */
            $itemIds = $source->items()->pluck('id')->all();
            $this->searchIndex->deleteByItemIds($itemIds);
            $source->items()->delete();
            $this->closeStandaloneProposals($source);
            $this->purgeDependencies->execute($source);
            $source->delete();

            app(BrainAssetStorageService::class)->erasePersonalData($source);
            app(LocalSourceSnapshotService::class)->forget($source->id);

            activity('ingest')
                ->causedBy($actor)
                ->event('source.removed')
                ->withProperties([
                    'organisation_id' => $source->organisation_id,
                    'source_id' => $source->id,
                    'name' => $source->name,
                    'items_removed' => count($itemIds),
                ])
                ->log('source.removed');
        });
    }

    /**
     * Retain standalone proposal decisions and replay IDs. Close unfinished writes
     * before unbinding so materialisation cannot select a different repository.
     */
    private function closeStandaloneProposals(Source $source): void
    {
        $proposals = Proposal::query()->where('source_id', $source->id)->whereNull('batch_id');
        (clone $proposals)->where('status', ProposalStatusEnum::Open)
            ->update(['status' => ProposalStatusEnum::Rejected]);
        (clone $proposals)->where('status', ProposalStatusEnum::Accepted)
            ->where(fn ($query) => $query->whereNull('materialisation_status')
                ->orWhereIn('materialisation_status', [ProposalMaterialisationStatusEnum::Pending, ProposalMaterialisationStatusEnum::Failed]))
            ->update([
                'materialisation_status' => ProposalMaterialisationStatusEnum::Conflict,
                'materialisation_error' => 'The proposal source was removed.',
            ]);
        $proposals->update(['source_id' => null]);
    }
}
