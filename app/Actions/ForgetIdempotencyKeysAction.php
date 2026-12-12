<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Principal;
use App\Models\Proposal;

/**
 * Clears the Idempotency-Key (#379) and its request fingerprint from the proposals and gap reports
 * of revoked, deleted or erased API keys. Such a key can never send a retry again, so the binding
 * has no further use; the proposals and reports themselves keep their own retention.
 *
 * Callers run it in the transaction that revokes or erases, and it only clears, so a retry of an
 * interrupted revocation or erasure clears again. A create that binds a key locks the key row and
 * skips the binding once the key is revoked (see the create actions), so no binding outlives this.
 */
final class ForgetIdempotencyKeysAction
{
    /**
     * @param  list<string>  $apiKeyIds
     */
    public function execute(array $apiKeyIds): void
    {
        foreach ([Proposal::class, GapReport::class] as $model) {
            $model::query()
                ->whereNotNull('idempotency_key')
                // A key deleted in the database (an owner's cascade) leaves api_key_id null: clear those too.
                ->where(fn ($query) => $query->whereIn('api_key_id', $apiKeyIds)->orWhereNull('api_key_id'))
                ->update(['idempotency_key' => null, 'idempotency_fingerprint' => null]);
        }
    }

    /**
     * The keys of these principals and of every agent they own, at any depth, as the access
     * directory walks the subtree for deactivation and erasure.
     *
     * @param  list<string>  $principalIds
     */
    public function forPrincipals(array $principalIds): void
    {
        $ownerIds = $principalIds;

        for ($owned = $principalIds; $owned !== [];) {
            $owned = array_values(array_diff(Principal::query()->whereIn('owner_principal_id', $owned)->pluck('id')->all(), $ownerIds));
            $ownerIds = [...$ownerIds, ...$owned];
        }

        $this->execute(array_values(ApiKey::query()->whereIn('owner_principal_id', $ownerIds)->pluck('id')->all()));
    }
}
