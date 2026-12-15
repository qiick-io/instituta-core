<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Require an explicitly named loopback fixture database before opening a connection. */
function performanceDatabase(): Connection
{
    $connection = DB::connection();
    $host = $connection->getConfig('host');
    $database = $connection->getDatabaseName();

    if (! app()->environment('testing') || $connection->getDriverName() !== 'mysql'
        || $host !== '127.0.0.1' || $connection->getConfig('unix_socket')
        || $connection->getConfig('read') || $connection->getConfig('write')
        || ! preg_match('/\Ainstituta_perf_[a-z0-9_]+\z/', $database)) {
        throw new RuntimeException('Use APP_ENV=testing and a dedicated loopback MySQL database named instituta_perf_<worktree>.');
    }

    return $connection;
}
