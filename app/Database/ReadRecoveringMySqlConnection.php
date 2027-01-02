<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;

/**
 * Retries only a read-only statement of a GET or HEAD request after MySQL drops the connection.
 *
 * A hibernating MySQL drops idle connections with 2006 "gone away" or 2013 "lost connection". A read
 * waits briefly for the server to wake, reconnects and runs once more. Laravel would also replay
 * any other statement once, which can apply a write twice when the server ran it before the drop,
 * so every other statement drops the stale connection and fails; the next query reconnects.
 */
final class ReadRecoveringMySqlConnection extends MySqlConnection
{
    public const int SERVER_GONE_AWAY = 2006;

    public const int LOST_CONNECTION_DURING_QUERY = 2013;

    private const int WAKE_DELAY_MILLISECONDS = 250;

    /** Locking reads, SELECT ... INTO and several statements in one string are not plain reads. */
    private const string NOT_READ_ONLY = '/;|\b(for\s+update|for\s+share|lock\s+in\s+share\s+mode|into)\b/i';

    /** @param array<int|string, mixed> $bindings */
    protected function tryAgainIfCausedByLostConnection(QueryException $exception, $query, $bindings, Closure $callback): mixed
    {
        $isLostConnection = in_array($exception->errorInfo[1] ?? null, [self::SERVER_GONE_AWAY, self::LOST_CONNECTION_DURING_QUERY], true)
            || $this->causedByLostConnection($exception);
        if (! $isLostConnection || $this->reconnecting) {
            throw $exception;
        }

        if (! self::isReadOnly($query) || $this->transactionLevel() > 0 || ! $this->isSafeRequest()) {
            $this->disconnect();

            throw $exception;
        }

        // The driver code is enough even if a proxy omits the standard wording.
        $this->reconnecting = true;
        try {
            Sleep::for(self::WAKE_DELAY_MILLISECONDS)->milliseconds();
            $this->reconnect();
        } finally {
            $this->reconnecting = false;
        }

        return $this->runQueryCallback($query, $bindings, $callback);
    }

    public static function isReadOnly(string $query): bool
    {
        return preg_match('/\A\s*select\s/i', $query) === 1 && preg_match(self::NOT_READ_ONLY, $query) !== 1;
    }

    private function isSafeRequest(): bool
    {
        return app()->bound('request') && in_array(request()->getMethod(), ['GET', 'HEAD'], true);
    }
}
