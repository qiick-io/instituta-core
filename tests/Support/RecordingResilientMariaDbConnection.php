<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Database\ResilientMariaDbConnection;
use RuntimeException;

/**
 * Simulates a waking MariaDB flex cluster for ResilientMariaDbConnection.
 *
 * Same recording surface as the MySQL double so refusal cases are asserted on both drivers.
 */
final class RecordingResilientMariaDbConnection extends ResilientMariaDbConnection
{
    use RecordsLostConnectionRetriesTrait;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct(
            static fn () => throw new RuntimeException('PDO must not be opened in this test.'),
            'testing',
            '',
            $this->defaultLostConnectionConfig('mariadb', $config),
        );
    }
}
