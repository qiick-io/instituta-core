<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Database\ResilientMySqlConnection;
use RuntimeException;

/**
 * Simulates a waking MySQL flex cluster for ResilientMySqlConnection.
 *
 * Overrides query execution and reconnect so the suite stays on SQLite and never
 * opens a real MySQL socket.
 */
final class RecordingResilientMySqlConnection extends ResilientMySqlConnection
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
            $this->defaultLostConnectionConfig('mysql', $config),
        );
    }
}
