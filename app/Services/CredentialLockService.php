<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Principal;
use Illuminate\Support\Facades\DB;
use Qiick\Access\SuperAdminMutex;

/**
 * The one lock order for credentials (#379), so a revocation, a deactivation, an erasure, a client
 * offboarding and a keyed create can never wait on each other in a cycle:
 *
 * 1. the super-admin mutex, when the transaction takes it at all;
 * 2. principal rows, in ascending id order;
 * 3. API key rows, in ascending id order;
 * 4. the rows the transaction then writes.
 *
 * Every caller takes everything it will lock in steps 1–3 through one call, at the start of its
 * outermost transaction. A later call in the same transaction locks only rows it already holds.
 */
final class CredentialLockService
{
    /**
     * @param  list<string>  $principalIds
     * @param  list<string>  $apiKeyIds
     */
    public function lock(array $principalIds, array $apiKeyIds, bool $withMutex = false): void
    {
        if ($withMutex) {
            SuperAdminMutex::acquire(DB::connection(), shouldAdvance: false);
        }

        if ($principalIds !== []) {
            Principal::query()->useWritePdo()->whereIn('id', $principalIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }

        if ($apiKeyIds !== []) {
            ApiKey::query()->useWritePdo()->whereIn('id', $apiKeyIds)->orderBy('id')->lockForUpdate()->pluck('id');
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
     * The keys these principals own.
     *
     * @param  list<string>  $principalIds
     * @return list<string>
     */
    public function keysOf(array $principalIds): array
    {
        return array_values(ApiKey::query()->useWritePdo()->whereIn('owner_principal_id', $principalIds)->pluck('id')->all());
    }
}
