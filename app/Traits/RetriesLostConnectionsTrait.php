<?php

declare(strict_types=1);

namespace App\Traits;

use Closure;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Bounded reconnect-and-retry for lost database connections.
 *
 * Laravel's Connection::tryAgainIfCausedByLostConnection reconnects once and
 * retries immediately. On a sleeping serverless MySQL (Laravel Cloud flex), that
 * second attempt often fails while the cluster is still waking. Idempotent reads
 * get a short backoff and a few more attempts; non-idempotent writes keep a
 * single reconnect retry so a write that may have landed is never repeated blindly.
 */
trait RetriesLostConnectionsTrait
{
    /**
     * Reconnect and retry after a lost connection, with backoff for read queries.
     *
     * @param  string  $query
     * @param  array<int, mixed>  $bindings
     * @return mixed
     *
     * @throws QueryException
     */
    protected function tryAgainIfCausedByLostConnection(QueryException $exception, $query, $bindings, Closure $callback)
    {
        if ($this->reconnecting || ! $this->isLostConnectionThrowable($exception)) {
            throw $exception;
        }

        $maximumAttempts = $this->isIdempotentReadQuery($query)
            ? max(1, (int) ($this->getConfig('lost_connection_read_retries') ?? 3))
            : 1;

        $backoffMilliseconds = max(0, (int) ($this->getConfig('lost_connection_retry_backoff_ms') ?? 100));
        $lastException = $exception;

        for ($attempt = 1; $attempt <= $maximumAttempts; $attempt++) {
            $this->reconnecting = true;

            try {
                $this->reconnect();
            } catch (Throwable $reconnectException) {
                $lastException = $this->queryExceptionFromReconnectFailure($reconnectException, $exception, $query, $bindings);

                if ($attempt === $maximumAttempts || ! $this->isLostConnectionThrowable($reconnectException)) {
                    throw $lastException;
                }

                $this->sleepBeforeLostConnectionRetry($attempt, $backoffMilliseconds);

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
                    || ! $this->isLostConnectionThrowable($retryException)
                ) {
                    throw $retryException;
                }

                $this->sleepBeforeLostConnectionRetry($attempt, $backoffMilliseconds);
            }
        }

        throw $lastException;
    }

    /**
     * Whether the SQL is safe to multi-retry after a reconnect (read-only surface).
     */
    protected function isIdempotentReadQuery(string $query): bool
    {
        $normalized = ltrim($query);

        return (bool) preg_match(
            '/^(select|show|describe|desc|explain|with)\b/i',
            $normalized,
        );
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    protected function queryExceptionFromReconnectFailure(
        Throwable $reconnectException,
        QueryException $originalException,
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

    protected function isLostConnectionThrowable(Throwable $throwable): bool
    {
        if ($this->causedByLostConnection($throwable)) {
            return true;
        }

        if (! $throwable instanceof QueryException) {
            return false;
        }

        $previous = $throwable->getPrevious();

        return $previous instanceof Throwable && $this->causedByLostConnection($previous);
    }

    protected function sleepBeforeLostConnectionRetry(int $attempt, int $backoffMilliseconds): void
    {
        if ($backoffMilliseconds === 0) {
            return;
        }

        usleep($backoffMilliseconds * 1000 * $attempt);
    }
}
