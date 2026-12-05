<?php

declare(strict_types=1);

namespace App\Database;

use App\Traits\RetriesLostConnectionsTrait;
use Illuminate\Database\MariaDbConnection;

/**
 * MariaDB connection that retries lost connections with backoff on idempotent reads.
 *
 * Same wake behaviour as ResilientMySqlConnection; keeps MariaDB grammar and schema
 * builders so a mariadb driver config still uses the correct dialect.
 */
class ResilientMariaDbConnection extends MariaDbConnection
{
    use RetriesLostConnectionsTrait;
}
