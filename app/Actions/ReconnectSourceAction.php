<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Models\GitCredential;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceOnboardingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Replaces source access without overwriting concurrent edits to the source settings. */
final readonly class ReconnectSourceAction
{
    public function __construct(private SourceOnboardingService $onboarding) {}

    public function execute(Source $source, PerimeterData $perimeter, User $actor, string $receipt, ?string $credentialId): void
    {
        DB::transaction(function () use ($source, $perimeter, $actor, $receipt, $credentialId): void {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);
            $this->onboarding->validateReconnect($receipt, $perimeter, $actor, $current, $credentialId);

            if ($credentialId !== null && ! GitCredential::query()->active()->where('organisation_id', $current->organisation_id)
                ->where('host', strtolower((string) parse_url($current->remote_url ?? '', PHP_URL_HOST)))->whereKey($credentialId)->exists()) {
                throw ValidationException::withMessages(['git_credential_id' => __('sources.check_again')]);
            }

            $current->forceFill([
                'git_credential_id' => $credentialId,
                'last_synced_commit' => null,
            ])->save();
            activity('sources')->performedOn($current)->causedBy($actor)->event('source.reconnected')
                ->withProperties(['git_credential_id' => $credentialId])->log('source.reconnected');
            app(QueueSourceSyncAction::class)->execute($current);
        });
    }
}
