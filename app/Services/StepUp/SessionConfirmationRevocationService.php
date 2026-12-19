<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
     * Deletes session rows with the proof. A separate session connection cannot join the proof's
     * transaction, so its rows go once that commits: a rolled-back revocation changes nothing.
     *
     * @param  Closure(ConnectionInterface): mixed  $delete
     */
    public function deleteSessions(Closure $delete): void
    {
        $sessions = DB::connection(config('session.connection'));

        if ($sessions->getName() === DB::connection()->getName()) {
            $delete($sessions);
        } else {
            DB::afterCommit(static fn (): mixed => $delete($sessions));
        }
    }

    /**
     * Only for the routes that revoke browsers. A refused proof changes nothing, so its audit
     * entry is committed and the refusal is raised afterwards.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $consumeProof
     * @return TResult
     */
    public function afterProof(Closure $consumeProof): mixed
    {
        $outcome = DB::transaction(function () use ($consumeProof): array {
            $this->deferred = [];

            try {
                $result = $consumeProof();

                foreach ($this->deferred ?? [] as [$userId, $sessionId]) {
                    $this->stepUp->invalidateSession($userId, $sessionId);
                }

                return ['result' => $result];
            } catch (HttpException $exception) {
                return $exception->getStatusCode() === Response::HTTP_LOCKED ? ['refusal' => $exception] : throw $exception;
            } finally {
                $this->deferred = null;
            }
        });

        return array_key_exists('refusal', $outcome) ? throw $outcome['refusal'] : $outcome['result'];
    }
}
