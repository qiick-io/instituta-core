<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Jobs\RewriteSourceScopeJob;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceScopeService;
use App\Services\SourceSyncService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Accepts an authorised move and keeps its index unavailable until the queued rewrite completes. */
final readonly class MoveSourceAction
{
    public function __construct(
        private SourceScopeService $scopes,
        private PerimeterScopeColumnsService $columns,
        private SourceSyncService $sync,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(User $actor, PerimeterData $session, Source $source, ScopeTypeEnum $destinationType, string $destinationId, string $originId, bool $shouldKeepSharing = false): bool
    {
        $lock = $this->sync->lockFor($source->id);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['scope_id' => __('sources.move_syncing')]);
        }

        try {
            $rewriteId = DB::transaction(function () use ($actor, $session, $source, $destinationType, $destinationId, $originId, $shouldKeepSharing): ?string {
                // Contract reads and client exports use this boundary to get a consistent index.
                Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
                $current = Source::query()->lockForUpdate()->findOrFail($source->id);
                Gate::forUser($actor)->authorize('move', [$current, $session]);
                $destination = $this->scopes->resolve($session, $destinationType, $destinationId);
                abort_if($destination === null || $destinationType === ScopeTypeEnum::Organisation, 403);

                if ($current->scope_rewrite_id !== null) {
                    throw ValidationException::withMessages(['scope_id' => __('sources.move_in_progress')]);
                }

                if ($current->scopeId() !== $originId) {
                    throw ValidationException::withMessages(['scope_id' => __('sources.move_scope_changed')]);
                }

                if ($current->scope_type === $destinationType && $current->scopeId() === $destinationId) {
                    return null;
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
                $rewriteId = Str::uuid7()->toString();
                $current->forceFill([...$newScope, 'scope_rewrite_id' => $rewriteId]);
                if ($current->isDirty('company_id')) {
                    app(ResetSourceApprovalsAction::class)->execute($current, $actor);
                } else {
                    $current->save();
                }

                SourcePolicyRequest::invalidate($current);
                $this->activity->log('sources', 'source.moved', 'source.moved', $current, $actor, [
                    'organisation_id' => $organisationId,
                    'from' => $previous,
                    'to' => $newScope,
                    'is_sharing_reconfirmed' => $shouldKeepSharing,
                ]);

                return $rewriteId;
            }, attempts: 3);
        } finally {
            $lock->release();
        }
        if ($rewriteId === null) {
            return false;
        }

        RewriteSourceScopeJob::dispatch($source->id, $rewriteId)->afterCommit();

        return true;
    }
}
