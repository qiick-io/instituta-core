<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use Closure;
use Illuminate\Support\Facades\DB;
use Qiick\Access\StepUp\StepUpService;

/**
 * Ends the identity confirmations of revoked browsers.
 *
 * The package rewrites the account's confirmation state when a proof is consumed, from the copy
 * it read before the protected action ran. A revocation written during that action would be
 * overwritten, so it is applied after the proof, in the same transaction and under the same
 * account lock.
 */
final class SessionConfirmationRevocationService
{
    /** @var list<array{string, string}>|null */
    private ?array $deferred = null;

    public function __construct(private readonly StepUpService $stepUp) {}

    public function revoke(string $userId, string $sessionId): void
    {
        if ($this->deferred === null) {
            $this->stepUp->invalidateSession($userId, $sessionId);

            return;
        }

        $this->deferred[] = [$userId, $sessionId];
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $consumeProof
     * @return TResult
     */
    public function afterProof(Closure $consumeProof): mixed
    {
        return DB::transaction(function () use ($consumeProof): mixed {
            $this->deferred = [];

            try {
                $result = $consumeProof();

                foreach ($this->deferred ?? [] as [$userId, $sessionId]) {
                    $this->stepUp->invalidateSession($userId, $sessionId);
                }

                return $result;
            } finally {
                $this->deferred = null;
            }
        });
    }
}
