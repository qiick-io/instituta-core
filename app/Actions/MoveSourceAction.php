<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Jobs\RewriteSourceScopeJob;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceScopeService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Stores a human-approved destination while the source retains its current ownership. */
final readonly class MoveSourceAction
{
    public function __construct(
        private SourceScopeService $scopes,
        private PerimeterScopeColumnsService $columns,
        private SourceSyncService $sync,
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

                if ($current->scopeId() !== $originId) {
                    throw ValidationException::withMessages(['scope_id' => __('sources.move_scope_changed')]);
                }

                if ($current->scope_type === $destinationType && $current->scopeId() === $destinationId) {
                    return null;
                }

                [$organisationId, $companyId, $productId] = $this->columns->columnsFor($destination);
                abort_unless($organisationId === $current->organisation_id && $companyId !== null, 403);

                if ($current->scope_rewrite_id !== null && ($current->scope_rewrite_failed_reason === null
                    || $current->scope_rewrite_company_id !== $companyId || $current->scope_rewrite_product_id !== $productId)) {
                    throw ValidationException::withMessages(['scope_id' => __($current->scope_rewrite_failed_reason === null
                        ? 'sources.move_in_progress' : 'sources.move_retry_destination')]);
                }

                if ($shouldKeepSharing) {
                    Gate::forUser($actor)->authorize('manageDisclosure', Source::class);
                    if (! $current->is_shared || $destinationType !== ScopeTypeEnum::Company) {
                        throw ValidationException::withMessages(['keep_sharing' => __('sources.share_company_only')]);
                    }
                }

                $rewriteId = Str::uuid7()->toString();
                $current->forceFill([
                    'scope_rewrite_id' => $rewriteId,
                    'scope_rewrite_company_id' => $companyId,
                    'scope_rewrite_product_id' => $productId,
                    'scope_rewrite_actor_id' => $actor->id,
                    'scope_rewrite_keeps_sharing' => $shouldKeepSharing,
                    'scope_rewrite_deferrals' => 0,
                    'scope_rewrite_failed_reason' => null,
                ])->save();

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
