<?php

declare(strict_types=1);

namespace App\Database;

use App\Traits\RetriesLostConnectionsTrait;
use Illuminate\Database\MySqlConnection;

/**
 * MySQL connection that retries lost connections with backoff on idempotent reads.
 *
 * Registered for the mysql driver so Laravel Cloud flex clusters that suspend after
 * idle can finish waking before the first cache/session/queue read fails the request.
 */
class ResilientMySqlConnection extends MySqlConnection
{
    use RetriesLostConnectionsTrait;
}
