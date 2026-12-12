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
 * Lock order (#379): revocation, deactivation and erasure lock and revoke the key rows first, then
 * clear, in one transaction; a keyed create locks its key row in its own transaction and refuses
 * once the key or an owner is inactive (IdempotencyKeyService::assertBindable). Either the create
 * commits first and the clear removes its binding, or it sees the revocation and writes nothing.
 * It only clears, so a retried revocation or erasure clears again.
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
     * Revokes and clears the keys of these principals and of every agent they own, at any depth, as
     * the access directory walks the subtree for deactivation and erasure. The key rows are locked
     * and revoked first, the order a keyed create takes, so no create can bind after the clear.
     *
     * @param  list<string>  $principalIds
     * @return list<string> The principals whose keys were revoked: these and every agent they own.
     */
    public function forPrincipals(array $principalIds): array
    {
        $ownerIds = $principalIds;

        for ($owned = $principalIds; $owned !== [];) {
            $owned = array_values(array_diff(Principal::query()->whereIn('owner_principal_id', $owned)->pluck('id')->all(), $ownerIds));
            $ownerIds = [...$ownerIds, ...$owned];
        }

        /** @var list<string> $apiKeyIds */
        $apiKeyIds = array_values(ApiKey::query()->useWritePdo()->whereIn('owner_principal_id', $ownerIds)->lockForUpdate()->pluck('id')->all());
        ApiKey::query()->whereIn('id', $apiKeyIds)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->execute($apiKeyIds);

        return $ownerIds;
    }
}
