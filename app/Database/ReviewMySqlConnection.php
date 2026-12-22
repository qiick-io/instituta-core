<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;

/** Gives a dropped Review read a brief wake window before Laravel's single query retry. */
final class ReviewMySqlConnection extends MySqlConnection
{
    public const int LOST_CONNECTION_DURING_QUERY = 2013;

    private const int WAKE_DELAY_MILLISECONDS = 250;

    /** @param array<int|string, mixed> $bindings */
    protected function tryAgainIfCausedByLostConnection(QueryException $exception, $query, $bindings, Closure $callback): mixed
    {
        if ($this->reconnecting || ($exception->errorInfo[1] ?? null) !== self::LOST_CONNECTION_DURING_QUERY
            || ! str_starts_with(strtolower(ltrim($query)), 'select ')
            || ! app()->bound('request') || ! request()->isMethod('GET') || ! request()->is('review/*')) {
            return parent::tryAgainIfCausedByLostConnection($exception, $query, $bindings, $callback);
        }

        // Laravel calls this only outside transactions and usually classifies the original error by message.
        // The driver code is sufficient here even if a proxy omits the standard wording.
        $this->reconnecting = true;
        try {
            Sleep::for(self::WAKE_DELAY_MILLISECONDS)->milliseconds();
            $this->reconnect();
        } finally {
            $this->reconnecting = false;
        }

        return $this->runQueryCallback($query, $bindings, $callback);
    }
}
