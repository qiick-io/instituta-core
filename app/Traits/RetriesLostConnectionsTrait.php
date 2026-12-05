<?php

declare(strict_types=1);

namespace App\Traits;

use Closure;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;
use Throwable;

/**
 * Bounded reconnect-and-retry for lost MySQL connections on safe reads only.
 *
 * Laravel reconnects once with no backoff. A sleeping Cloud MySQL flex cluster
 * often needs several short attempts while it wakes. This trait retries only
 * session-independent SELECT/SHOW statements outside any transaction, never
 * writes, and stops when a wall-clock budget is spent. Reconnect discards
 * session variables and locks, so those queries are refused rather than replayed.
 */
trait RetriesLostConnectionsTrait
{
    /**
     * True after a statement that binds work to the current server session.
     */
    protected bool $sessionStateTouched = false;

    /**
     * Register a before-executing hook that records session-bound statements.
     */
    protected function registerLostConnectionSessionTracking(): void
    {
        $this->beforeExecuting(function (string $query): void {
            if ($this->queryMutatesSessionState($query)) {
                $this->sessionStateTouched = true;
            }
        });
    }

    /**
     * Reconnect and retry only safe reads after a transient lost connection.
     *
     * @param  string  $query
     * @param  array<int, mixed>  $bindings
     * @return mixed
     *
     * @throws QueryException
     */
    protected function tryAgainIfCausedByLostConnection(QueryException $exception, $query, $bindings, Closure $callback)
    {
        if ($this->reconnecting) {
            throw $exception;
        }

        if (! (bool) ($this->getConfig('lost_connection_retry') ?? true)) {
            return parent::tryAgainIfCausedByLostConnection($exception, $query, $bindings, $callback);
        }

        if (
            ! $this->isTransientLostConnection($exception)
            || ! $this->canReplayAfterLostConnection($query)
        ) {
            throw $exception;
        }

        $maximumAttempts = max(1, min(10, (int) ($this->getConfig('lost_connection_read_retries') ?? 3)));
        $backoffMilliseconds = max(0, min(2_000, (int) ($this->getConfig('lost_connection_retry_backoff_ms') ?? 100)));
        $budgetMilliseconds = max(1, min(30_000, (int) ($this->getConfig('lost_connection_retry_budget_ms') ?? 5_000)));
        $deadline = hrtime(true) + ($budgetMilliseconds * 1_000_000);
        $lastException = $exception;

        for ($attempt = 1; $attempt <= $maximumAttempts; $attempt++) {
            if (hrtime(true) >= $deadline) {
                throw $lastException;
            }

            $this->reconnecting = true;

            try {
                $this->reconnect();
                $this->sessionStateTouched = false;
            } catch (Throwable $reconnectException) {
                $lastException = $this->queryExceptionFromReconnectFailure($reconnectException, $query, $bindings);

                if (
                    $attempt === $maximumAttempts
                    || ! $this->isTransientLostConnection($reconnectException)
                    || hrtime(true) >= $deadline
                ) {
                    throw $lastException;
                }

                $this->sleepBeforeLostConnectionRetry($attempt, $backoffMilliseconds, $deadline);

                continue;
            } finally {
                $this->reconnecting = false;
            }

            try {
                return $this->runQueryCallback($query, $bindings, $callback);
            } catch (QueryException $retryException) {
                $lastException = $retryException;

                if (
                    $attempt === $maximumAttempts
                    || ! $this->isTransientLostConnection($retryException)
                    || hrtime(true) >= $deadline
                ) {
                    throw $retryException;
                }

                $this->sleepBeforeLostConnectionRetry($attempt, $backoffMilliseconds, $deadline);
            }
        }

        throw $lastException;
    }

    /**
     * Whether this query may move onto a fresh connection after a disconnect.
     */
    protected function canReplayAfterLostConnection(string $query): bool
    {
        if ($this->transactions >= 1 || $this->isInsideRawTransaction()) {
            return false;
        }

        if ($this->sessionStateTouched) {
            return false;
        }

        return $this->isSafeReconnectableRead($query);
    }

    /**
     * SELECT/SHOW only: no locking reads, no session functions, no CTE writes.
     */
    protected function isSafeReconnectableRead(string $query): bool
    {
        $normalized = preg_replace('/\s+/', ' ', ltrim($query)) ?? '';

        if (! preg_match('/^(select|show)\b/i', $normalized)) {
            return false;
        }

        if (preg_match('/\b(for\s+update|lock\s+in\s+share\s+mode|for\s+share)\b/i', $normalized) === 1) {
            return false;
        }

        if (preg_match('/\b(get_lock|release_lock|is_used_lock|is_free_lock)\s*\(/i', $normalized) === 1) {
            return false;
        }

        if (preg_match('/\binto\s+(outfile|dumpfile|@)/i', $normalized) === 1) {
            return false;
        }

        if (preg_match('/\bfor\s+xml\b/i', $normalized) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Statements whose effects live only on the current server session.
     */
    protected function queryMutatesSessionState(string $query): bool
    {
        $normalized = preg_replace('/\s+/', ' ', ltrim($query)) ?? '';

        return (bool) preg_match(
            '/^(set|use|create\s+temporary|drop\s+temporary|lock\s+tables|unlock\s+tables|savepoint|release\s+savepoint|xa\s+)\b/i',
            $normalized,
        ) || (bool) preg_match(
            '/\b(get_lock|release_lock)\s*\(/i',
            $normalized,
        );
    }

    /**
     * Raw PDO beginTransaction bypasses Laravel's transaction counter.
     */
    protected function isInsideRawTransaction(): bool
    {
        $pdo = $this->pdo;

        if (! $pdo instanceof PDO) {
            return false;
        }

        try {
            return $pdo->inTransaction();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Classify transient disconnects from PDO errorInfo, not the formatted QueryException.
     */
    protected function isTransientLostConnection(Throwable $throwable): bool
    {
        $pdoException = $this->pdoExceptionFrom($throwable);

        if (! $pdoException instanceof PDOException) {
            return false;
        }

        $sqlState = isset($pdoException->errorInfo[0]) && is_string($pdoException->errorInfo[0])
            ? $pdoException->errorInfo[0]
            : null;
        $driverCode = isset($pdoException->errorInfo[1]) && is_numeric($pdoException->errorInfo[1])
            ? (int) $pdoException->errorInfo[1]
            : $this->mysqlDriverCodeFromMessage($pdoException->getMessage());

        if (in_array($driverCode, [2002, 2003, 2006, 2013], true)) {
            return true;
        }

        if (is_string($sqlState) && str_starts_with($sqlState, '08')) {
            return true;
        }

        $message = $pdoException->getMessage();

        return str_contains(strtolower($message), 'server has gone away')
            || str_contains(strtolower($message), 'lost connection to mysql server')
            || str_contains(strtolower($message), 'connection refused')
            || str_contains(strtolower($message), 'connection timed out')
            || str_contains(strtolower($message), 'operation timed out')
            || str_contains(strtolower($message), 'operation now in progress');
    }

    protected function pdoExceptionFrom(Throwable $throwable): ?PDOException
    {
        // QueryException extends PDOException; prefer the underlying driver exception.
        if ($throwable instanceof QueryException) {
            $previous = $throwable->getPrevious();

            return $previous instanceof PDOException ? $previous : $throwable;
        }

        return $throwable instanceof PDOException ? $throwable : null;
    }

    protected function mysqlDriverCodeFromMessage(string $message): ?int
    {
        if (preg_match('/\b(2002|2003|2006|2013)\b/', $message, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    protected function queryExceptionFromReconnectFailure(
        Throwable $reconnectException,
        string $query,
        array $bindings,
    ): QueryException {
        if ($reconnectException instanceof QueryException) {
            return $reconnectException;
        }

        return new QueryException(
            $this->getName() ?? 'mysql',
            $query,
            $bindings,
            $reconnectException,
        );
    }

    protected function sleepBeforeLostConnectionRetry(int $attempt, int $backoffMilliseconds, int $deadlineNanoseconds): void
    {
        if ($backoffMilliseconds === 0) {
            return;
        }

        $remainingNanoseconds = $deadlineNanoseconds - hrtime(true);

        if ($remainingNanoseconds <= 0) {
            return;
        }

        $sleepNanoseconds = min(
            $remainingNanoseconds,
            $backoffMilliseconds * 1_000_000 * $attempt,
        );

        if ($sleepNanoseconds > 0) {
            usleep((int) ($sleepNanoseconds / 1_000));
        }
    }
}
