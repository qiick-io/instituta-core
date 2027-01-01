<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Principal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * The one lock order for credentials (#379), so a revocation, a deactivation, an erasure, a client
 * offboarding, a keyed create, a key issuance or rotation, an OAuth grant revocation and a principal
 * reactivation can never wait on each other in a cycle:
 *
 * 1. the super-admin mutex, when the transaction takes it at all;
 * 2. principal rows, in ascending id order;
 * 3. API key rows, in ascending id order;
 * 4. OAuth grant bindings and Passport rows;
 * 5. the organisation row, then source rows;
 * 6. the rows the transaction then writes.
 *
 * Every caller takes everything it will lock in steps 1–3 through one call, at the start of its
 * outermost transaction. A later call in the same transaction locks only rows it already holds.
 */
final class CredentialLockService
{
    /**
     * Step 1. Shutdown and offboarding take it before they enumerate the credentials they will lock,
     * so no key issued meanwhile (issuance takes it too) escapes the set.
     */
    public function mutex(): void
    {
        AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);
    }

    /**
     * Steps 2 and 3. The locking reads return the rows as last committed; validate against these,
     * never against an earlier plain read, which on InnoDB REPEATABLE READ is the transaction's
     * snapshot and can predate a revocation.
     *
     * @param  list<string>  $principalIds
     * @param  list<string>  $apiKeyIds
     * @return array{principals: Collection<string, Principal>, keys: Collection<string, ApiKey>}
     */
    public function lock(array $principalIds, array $apiKeyIds): array
    {
        return [
            'principals' => $principalIds === [] ? new Collection : Principal::query()->useWritePdo()->select('principals.*')->whereIn('id', $principalIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id'),
            'keys' => $apiKeyIds === [] ? new Collection : ApiKey::query()->useWritePdo()->select('api_keys.*')->whereIn('id', $apiKeyIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id'),
        ];
    }

    /**
     * Take the credential's foreign-key locks in the same order as lifecycle writers.
     * Use at the start of transactions that only reference these rows.
     */
    public function share(string $principalId, ?string $apiKeyId, bool $shouldWait = true): void
    {
        $connection = DB::connection();
        if (! $shouldWait && $connection instanceof MySqlConnection && ! $connection->isMaria()) {
            Principal::query()->lock('for share nowait')->find($principalId, ['id']);
            if ($apiKeyId !== null) {
                ApiKey::query()->lock('for share nowait')->find($apiKeyId, ['id']);
            }

            return;
        }

        Principal::query()->sharedLock()->find($principalId, ['id']);

        if ($apiKeyId !== null) {
            ApiKey::query()->sharedLock()->find($apiKeyId, ['id']);
        }
    }

    /**
     * These principals and every agent they own, at any depth, as the access directory walks the
     * subtree for deactivation and erasure.
     *
     * @param  list<string>  $principalIds
     * @return list<string>
     */
    public function withOwnedAgents(array $principalIds): array
    {
        $ownerIds = $principalIds;

        for ($owned = $principalIds; $owned !== [];) {
            $owned = array_values(array_diff(Principal::query()->useWritePdo()->whereIn('owner_principal_id', $owned)->pluck('id')->all(), $ownerIds));
            $ownerIds = [...$ownerIds, ...$owned];
        }

        return $ownerIds;
    }

    /**
     * This principal and each owner above it, read before locking: lock these, then validate with
     * isChainActive against the locked rows.
     *
     * @return list<string>
     */
    public function ownerChain(?string $principalId): array
    {
        $ids = [];

        while ($principalId !== null && ! in_array($principalId, $ids, true)) {
            $ids[] = $principalId;
            $principalId = Principal::query()->useWritePdo()->whereKey($principalId)->value('owner_principal_id');
        }

        return $ids;
    }

    /**
     * The principal and each owner above it, among the locked rows, are neither deactivated nor
     * expired. An owner missing from the locked set means the chain changed after it was read:
     * refused rather than trusted.
     *
     * @param  Collection<string, Principal>  $locked
     */
    public function isChainActive(?string $principalId, Collection $locked): bool
    {
        for ($seen = []; $principalId !== null; $principalId = $principal->owner_principal_id) {
            $principal = $locked->get($principalId);

            if ($principal === null || in_array($principalId, $seen, true) || $principal->deactivated_at !== null || $principal->expires_at?->isPast()) {
                return false;
            }

            $seen[] = $principalId;
        }

        return true;
    }

    /**
     * The keys these principals own.
     *
     * @param  list<string>  $principalIds
     * @return list<string>
     */
    public function keysOf(array $principalIds, ?CredentialKindEnum $credentialKind = null): array
    {
        $keys = ApiKey::query()->useWritePdo()->whereIn('owner_principal_id', $principalIds);
        if ($credentialKind !== null) {
            $keys->where('credential_kind', $credentialKind->value);
        }

        return array_values($keys->pluck('id')->all());
    }
}
