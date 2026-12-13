<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\SourcePersonalDataConfirmationData;
use App\Enums\SourceProviderEnum;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Services\ActivityEventLoggerService;
use App\Services\LocalSourceSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Publishes a new approval or revokes the existing one. */
final class SetSourcePersonalDataAction
{
    public function execute(Source $source, SourcePersonalDataConfirmationData $confirmation): void
    {
        DB::transaction(function () use ($source, $confirmation): void {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);
            abort_if($current->provider === SourceProviderEnum::Native, 403);

            if (! hash_equals($current->personalDataConfigurationFingerprint(), $confirmation->fingerprint)) {
                throw ValidationException::withMessages([
                    'personal_data_configuration' => __('The repository or its personal data setting changed. Review it and try again.'),
                ]);
            }

            $policyRequestId = SourcePolicyRequest::consume($current, SourcePolicyRequest::KIND_PERSONAL_DATA, $confirmation->policyRequestId, $confirmation->allowsPersonalData);
            $previous = $current->personal_data_consent_id !== null;

            if ($previous === $confirmation->allowsPersonalData) {
                return;
            }

            if ($previous) {
                app(LocalSourceSnapshotService::class)->forget($current->id);
            }

            $current->forceFill([
                'personal_data_consent_id' => $confirmation->allowsPersonalData ? Str::uuid7()->toString() : null,
                // Scheduled sync must re-read even if Git still points at the same commit.
                'last_synced_commit' => null,
            ])->save();

            SourcePolicyRequest::invalidate($current, SourcePolicyRequest::KIND_PERSONAL_DATA);
            app(ActivityEventLoggerService::class)->sourcePersonalDataChanged($current, $previous, $confirmation->actor, $policyRequestId);
        }, attempts: 3);
    }
}
