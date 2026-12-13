<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Data\SourceTrustConfirmationData;
use App\Enums\SourceProviderEnum;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Services\SourceTrustService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sets an operator ceiling. Demotions take effect immediately, while promotions require a sync. */
final class SetSourceTrustAction
{
    public function execute(Source $source, TrustLevelEnum $ceiling, ?SourceTrustConfirmationData $confirmation = null, bool $shouldQueuePromotion = true): void
    {
        DB::transaction(function () use ($source, $ceiling, $confirmation, $shouldQueuePromotion): void {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);
            abort_if($current->provider === SourceProviderEnum::Native, 403);
            $previous = $current->maximum_trust_level;
            $isPromotion = $previous->cappedBy($ceiling) !== $ceiling;

            if ($confirmation !== null) {
                $this->validateConfirmation($confirmation, $current, $isPromotion, $ceiling);
            }

            // The confirmed request is consumed once, before the change makes every request stale.
            $policyRequestId = SourcePolicyRequest::consume($current, SourcePolicyRequest::KIND_TRUST, $confirmation?->policyRequestId, $ceiling);

            if ($previous === $ceiling) {
                return;
            }

            $current->forceFill([
                'maximum_trust_level' => $ceiling,
                'trust_level' => $current->trust_level->cappedBy($ceiling),
                'last_synced_commit' => null,
            ])->save();

            SourcePolicyRequest::invalidate($current, SourcePolicyRequest::KIND_TRUST);
            app(SourceTrustService::class)->recordCeilingChange($current, $previous, $confirmation?->actor, $policyRequestId);

            if ($isPromotion && $confirmation !== null && $shouldQueuePromotion) {
                app(QueueSourceSyncAction::class)->execute($current, Str::uuid7()->toString());
            }
        }, attempts: 3);
    }

    /** Verify the exact named repository and direction under the same lock as the write. */
    private function validateConfirmation(
        SourceTrustConfirmationData $confirmation,
        Source $current,
        bool $isPromotion,
        TrustLevelEnum $ceiling,
    ): void {
        if (! hash_equals($current->trustConfigurationFingerprint(), $confirmation->fingerprint)) {
            throw ValidationException::withMessages([
                'trust_configuration' => __('The repository or its trust level changed. Review it and try again.'),
            ]);
        }

        if (! $isPromotion) {
            return;
        }

        $errors = [];

        if (! $confirmation->isConfirmed) {
            $errors['confirmed'] = __('Confirm the trust increase before continuing.');
        }

        if ($ceiling === TrustLevelEnum::Authoritative && $confirmation->sourceName !== $current->name) {
            $errors['source_name_confirmation'] = __('Type the exact repository name to confirm.');
        }

        if (! $confirmation->hasConfirmedPassword) {
            $errors['password'] = __('Confirm your current password to raise trust.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
