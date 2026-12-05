<?php

declare(strict_types=1);

namespace App\Database;

use App\Traits\RetriesLostConnectionsTrait;
use Illuminate\Database\MySqlConnection;

/**
 * MySQL connection that retries lost connections only for safe SELECT/SHOW reads.
 *
 * Registered for the mysql driver so Laravel Cloud flex clusters that suspend after
 * idle can finish waking before the first cache/session read fails the request.
 * Writes and session-bound work are never replayed onto a new connection.
 */
class ResilientMySqlConnection extends MySqlConnection
{
    use RetriesLostConnectionsTrait;

    /**
     * @param  \PDO|\Closure():\PDO  $pdo
     * @param  array<string, mixed>  $config
     */
    public function __construct($pdo, string $database = '', string $tablePrefix = '', array $config = [])
    {
        parent::__construct($pdo, $database, $tablePrefix, $config);

        $this->registerLostConnectionSessionTracking();
    }
}
