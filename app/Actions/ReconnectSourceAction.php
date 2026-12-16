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

/** Replaces source access without overwriting concurrent edits to the source settings. */
final readonly class ReconnectSourceAction
{
    public function __construct(private SourceOnboardingService $onboarding) {}

    public function execute(Source $source, PerimeterData $perimeter, User $actor, string $receipt, ?string $credentialId): void
    {
        DB::transaction(function () use ($source, $perimeter, $actor, $receipt, $credentialId): void {
            Organisation::query()->sharedLock()->findOrFail($source->organisation_id);
            $current = Source::query()->where('organisation_id', $source->organisation_id)->lockForUpdate()->findOrFail($source->id);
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
