<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SearchIndexWriterService;
use App\Services\SourceScopeService;
use App\Services\SourceSyncService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Reassigns a source and its live and historical index under one transaction. */
final readonly class MoveSourceAction
{
    public function __construct(
        private SourceScopeService $scopes,
        private PerimeterScopeColumnsService $columns,
        private SourceSyncService $sync,
        private SearchIndexWriterService $search,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(User $actor, PerimeterData $session, Source $source, ScopeTypeEnum $destinationType, string $destinationId, string $originId, bool $shouldKeepSharing = false): void
    {
        $lock = $this->sync->lockFor($source->id);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['scope_id' => __('sources.move_syncing')]);
        }

        try {
            DB::transaction(function () use ($actor, $session, $source, $destinationType, $destinationId, $originId, $shouldKeepSharing): void {
                // Contract reads and client exports use this boundary to get a consistent index.
                Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
                $current = Source::query()->lockForUpdate()->findOrFail($source->id);
                Gate::forUser($actor)->authorize('move', [$current, $session]);
                $destination = $this->scopes->resolve($session, $destinationType, $destinationId);
                abort_if($destination === null || $destinationType === ScopeTypeEnum::Organisation, 403);

                if ($current->scopeId() !== $originId) {
                    throw ValidationException::withMessages(['scope_id' => __('sources.move_scope_changed')]);
                }

                if ($current->scope_type === $destinationType && $current->scopeId() === $destinationId) {
                    return;
                }

                $wasShared = $current->is_shared;
                if ($shouldKeepSharing) {
                    Gate::forUser($actor)->authorize('manageDisclosure', Source::class);
                    if (! $wasShared || $destinationType !== ScopeTypeEnum::Company) {
                        throw ValidationException::withMessages(['keep_sharing' => __('sources.share_company_only')]);
                    }

                    app(ResetLegacySourceSharingAction::class)->execute();
                    $current->refresh();
                }

                [$organisationId, $companyId, $productId] = $this->columns->columnsFor($destination);
                abort_unless($organisationId === $current->organisation_id, 403);
                $previous = [...Arr::only($current->getRawOriginal(), Source::SCOPE_FIELDS), 'is_shared' => $wasShared];
                $columns = ['organisation_id' => $organisationId, 'company_id' => $companyId, 'product_id' => $productId];
                $newScope = [...$columns, 'scope_type' => $destinationType->value, 'is_shared' => $shouldKeepSharing];
                $current->forceFill($newScope);
                if ($current->isDirty('company_id')) {
                    app(ResetSourceApprovalsAction::class)->execute($current, $actor);
                } else {
                    $current->save();
                }

                $this->rewriteIndex($current, $columns);
                SourcePolicyRequest::invalidate($current);
                $this->activity->log('sources', 'source.moved', 'source.moved', $current, $actor, [
                    'organisation_id' => $organisationId,
                    'from' => $previous,
                    'to' => $newScope,
                    'is_sharing_reconfirmed' => $shouldKeepSharing,
                ]);
            }, attempts: 3);
        } finally {
            $lock->release();
        }
    }

    /** @param array{organisation_id: string, company_id: string|null, product_id: string|null} $columns */
    private function rewriteIndex(Source $source, array $columns): void
    {
        $items = DB::table('items')->where('source_id', $source->id);
        $itemIds = (clone $items)->select('id');
        $items->update($columns);

        // Revisions, aliases and changes can outlive their live item.
        foreach (['item_aliases', 'item_changes'] as $table) {
            DB::table($table)->where('source_id', $source->id)->update($columns);
        }
        ItemRevision::query()->where('source_id', $source->id)->eachById(static function (ItemRevision $revision) use ($columns): void {
            $metadata = $revision->metadata;
            $metadata['item'] = array_replace($metadata['item'], $columns);

            // Snapshot reads hydrate directly from this payload and sync deduplicates by its hash.
            $revision->forceFill([
                ...$columns,
                'metadata' => $metadata,
                'revision_hash' => hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR)),
            ])->save();
        });

        foreach (['item_sections', 'structured_tables', 'structured_rows'] as $table) {
            DB::table($table)->whereIn('item_id', $itemIds)->update($columns);
        }

        // An edge belongs to its origin; incoming links retain their own source's scope.
        DB::table('item_links')->whereIn('from_item_id', $itemIds)->update($columns);
        $this->search->moveItems($itemIds, $columns);
    }
}
