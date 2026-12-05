<?php

declare(strict_types=1);

namespace App\Database;

use App\Traits\RetriesLostConnectionsTrait;
use Illuminate\Database\MariaDbConnection;

/**
 * MariaDB connection that retries lost connections only for safe SELECT/SHOW reads.
 *
 * Same wake policy as ResilientMySqlConnection; keeps MariaDB grammar and schema
 * builders so a mariadb driver config still uses the correct dialect.
 */
class ResilientMariaDbConnection extends MariaDbConnection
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
