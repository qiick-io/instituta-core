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

    /**
     * Functions and keywords before a parenthesis that have no side effects. Anything else, such as
     * GET_LOCK, RELEASE_LOCK, SLEEP or a stored function, makes the statement not retryable.
     *
     * shortcut: an allowlist of what this app's reads use, add a pure function here when a read needs it.
     */
    private const array SIDE_EFFECT_FREE_CALLS = [
        'against', 'and', 'any', 'as', 'avg', 'cast', 'ceil', 'char_length', 'coalesce', 'concat', 'count', 'date',
        'dense_rank', 'exists', 'first_value', 'floor', 'from', 'greatest', 'group_concat', 'if', 'ifnull', 'in',
        'json_contains', 'json_extract', 'json_length', 'json_unquote', 'lag', 'lead', 'least', 'left', 'length',
        'lower', 'match', 'max', 'min', 'not', 'nullif', 'octet_length', 'on', 'or', 'over', 'rank', 'replace',
        'right', 'round', 'row_number', 'select', 'substr', 'substring', 'sum', 'trim', 'union', 'upper', 'using',
        'when', 'where',
    ];

    /** @param array<int|string, mixed> $bindings */
    protected function tryAgainIfCausedByLostConnection(QueryException $exception, $query, $bindings, Closure $callback): mixed
    {
        // A driver code decides alone. Only without one does the driver message count: the QueryException
        // message also holds the SQL, and a table name can contain the wording.
        $driverCode = $exception->errorInfo[1] ?? null;
        $driverError = $exception->getPrevious();
        $isLostConnection = is_int($driverCode)
            ? in_array($driverCode, [self::SERVER_GONE_AWAY, self::LOST_CONNECTION_DURING_QUERY], true)
            : $driverError !== null && $this->causedByLostConnection($driverError);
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
        // A literal's text must not look like a call. A quoted name becomes a word outside the allowlist,
        // so a quoted stored function such as `db`.`fn`() is still refused.
        $code = (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', '?', $query);
        $code = (string) preg_replace('/`[^`]*`/', 'quoted_name', $code);
        // A qualified name before "(" is a stored function even when its last part looks built in, and
        // "@" assigns or reads a session variable.
        if (preg_match('/\A\s*select\s/i', $code) !== 1 || preg_match(self::NOT_READ_ONLY, $code) === 1
            || str_contains($code, '@') || preg_match('/\.\s*[a-z_][a-z0-9_$]*\s*\(/i', $code) === 1) {
            return false;
        }

        preg_match_all('/([a-z_][a-z0-9_$]*)\s*\(/i', $code, $calls);

        return array_diff(array_map(strtolower(...), $calls[1]), self::SIDE_EFFECT_FREE_CALLS) === [];
    }

    private function isSafeRequest(): bool
    {
        return app()->bound('request') && in_array(request()->getMethod(), ['GET', 'HEAD'], true);
    }
}
