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
        $this->lockAccount($userId);

        if ($this->deferred === null) {
            $this->stepUp->invalidateSession($userId, $sessionId);

            return;
        }

        $this->deferred[] = [$userId, $sessionId];
    }

    /**
     * Takes the account's confirmation state lock, as every protected request of that account
     * does before it reads its session row. A revocation that deleted session rows first would
     * hold what such a request waits for while waiting for what it holds.
     */
    public function lockAccount(string $userId): void
    {
        $this->stepUp->lockAccountState($userId);
    }

    /**
     * Deletes session rows in the transaction that consumes the proof. Rows on another connection
     * could survive a failure after that commit, with the proof spent, so they are refused.
     *
     * @param  Closure(ConnectionInterface): mixed  $delete
     */
    public function deleteSessions(Closure $delete): void
    {
        $sessions = DB::connection(config('session.connection'));
        abort_if(
            config('session.driver') === 'database' && $sessions->getName() !== DB::connection()->getName(),
            Response::HTTP_SERVICE_UNAVAILABLE,
            __('Browser sessions can only be revoked when they are stored on the application database connection.'),
        );

        $delete($sessions);
    }

    /**
     * Only for the routes that revoke browsers. A refused proof changes nothing, so its audit
     * entry is committed and the refusal is raised afterwards.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $consumeProof
     * @param  list<string>  $accountIds  Accounts to lock before any credential or role write.
     * @return TResult
     */
    public function afterProof(Closure $consumeProof, array $accountIds = []): mixed
    {
        sort($accountIds, SORT_STRING);
        $outcome = DB::transaction(function () use ($consumeProof, $accountIds): array {
            foreach (array_unique($accountIds) as $accountId) {
                $this->lockAccount($accountId);
            }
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
