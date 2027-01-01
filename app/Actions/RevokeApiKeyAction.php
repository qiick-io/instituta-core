<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Revokes an API key immediately (idempotent when already revoked).
 *
 * Clears the rotation grace window so a previous secret cannot outlive revocation.
 */
final class RevokeApiKeyAction
{
    public function execute(ApiKey $key, ?User $actor = null): ApiKey
    {
        return DB::transaction(function () use ($key, $actor): ApiKey {
            // The key row first, the lock a keyed create takes, then the clear (#379). Reloaded under
            // the lock so a concurrent or repeated revocation sees the current state.
            $locked = ApiKey::query()->useWritePdo()->whereKey($key->id)->lockForUpdate()->firstOrFail();
            $key->setRawAttributes($locked->getAttributes(), sync: true);
            $isRevoked = $key->revoked_at !== null;

            if (! $isRevoked) {
                $key->load('principal.ownerPrincipal');
                $reason = match (true) {
                    $actor === null => ApiKeyRevocationReasonEnum::System,
                    $actor->id === $key->principal?->user_id,
                    $actor->id === $key->principal?->ownerPrincipal?->user_id => ApiKeyRevocationReasonEnum::User,
                    default => ApiKeyRevocationReasonEnum::Admin,
                };

                $key->forceFill([
                    'revoked_at' => now(),
                    'revoked_by' => $actor?->id,
                    'revocation_reason' => $reason->value,
                    'previous_key_prefix' => null,
                    'previous_key_hash' => null,
                    'previous_key_valid_until' => null,
                ])->save();
            }

            // Also on an already revoked key, so a retry completes an interrupted cleanup.
            app(ForgetIdempotencyKeysAction::class)->execute([$key->id]);

            if ($isRevoked) {
                return $key;
            }

            $activity = activity('api-keys')
                ->performedOn($key)
                ->event('revoked')
                ->withProperties([
                    'name' => $key->name,
                    'scopes' => $key->scopes,
                    'key_prefix' => $key->key_prefix,
                    'organisation_id' => $key->principal?->organisation_id,
                    'owner_principal_id' => $key->owner_principal_id,
                ]);
            ($actor === null ? $activity->causedByAnonymous() : $activity->causedBy($actor))->log('revoked');

            return $key;
        });
    }
}
