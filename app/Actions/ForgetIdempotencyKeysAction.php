<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\GapReport;
use App\Models\Proposal;

/**
 * Clears the Idempotency-Key (#379) and its request fingerprint from the proposals and gap reports
 * of revoked, deleted or erased API keys. Such a key can never send a retry again, so the binding
 * has no further use; the proposals and reports themselves keep their own retention.
 */
final class ForgetIdempotencyKeysAction
{
    /**
     * @param  list<string>  $apiKeyIds
     */
    public function execute(array $apiKeyIds): void
    {
        if ($apiKeyIds === []) {
            return;
        }

        foreach ([Proposal::class, GapReport::class] as $model) {
            $model::query()
                ->whereIn('api_key_id', $apiKeyIds)
                ->whereNotNull('idempotency_key')
                ->update(['idempotency_key' => null, 'idempotency_fingerprint' => null]);
        }
    }
}
