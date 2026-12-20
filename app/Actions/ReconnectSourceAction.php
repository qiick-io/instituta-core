<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourceOnboardingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Replaces source access without overwriting concurrent edits to the source settings. */
final readonly class ReconnectSourceAction
{
    public function __construct(private SourceOnboardingService $onboarding) {}

    public function execute(Source $source, PerimeterData $perimeter, User $actor, string $receipt, ?string $credentialId, bool $hasConfirmedCredentialChange = false): void
    {
        DB::transaction(function () use ($source, $perimeter, $actor, $receipt, $credentialId, $hasConfirmedCredentialChange): void {
            Organisation::query()->sharedLock()->findOrFail($source->organisation_id);
            $current = Source::query()->where('organisation_id', $source->organisation_id)->lockForUpdate()->findOrFail($source->id);
            // The identity confirmation compared the form with an earlier read of this row.
            if (! $hasConfirmedCredentialChange && $credentialId !== $current->connection_id) {
                throw ValidationException::withMessages(['git_credential_id' => __('This source changed while you were editing. Reload it and save again.')]);
            }
            $this->onboarding->validateReconnect($receipt, $perimeter, $actor, $current, $credentialId);
            app(SourceCredentialRequirementService::class)->validateBinding($current->organisation_id, $current->remote_url, $credentialId);

            $current->forceFill([
                'connection_id' => $credentialId,
                'access_mode' => $credentialId === null ? 'anonymous' : 'connection',
                'last_synced_commit' => null,
            ])->save();
            activity('sources')->performedOn($current)->causedBy($actor)->event('source.reconnected')
                ->withProperties(['git_credential_id' => $credentialId])->log('source.reconnected');
            app(QueueSourceSyncAction::class)->execute($current);
        });
    }
}
