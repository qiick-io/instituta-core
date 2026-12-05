<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Database\ResilientMySqlConnection;
use Closure;
use Illuminate\Database\QueryException;
use PDOException;
use RuntimeException;

/**
 * Simulates a waking MySQL flex cluster: lost connections, then success.
 *
 * Overrides query execution and reconnect so the suite stays on SQLite and never
 * opens a real MySQL socket.
 */
final class RecordingResilientMySqlConnection extends ResilientMySqlConnection
{
    public int $reconnectCount = 0;

    /** @var list<string> */
    public array $failMessages = [];

    /** @var list<string> */
    public array $reconnectFailMessages = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct(
            static fn () => throw new RuntimeException('PDO must not be opened in this test.'),
            'testing',
            '',
            array_merge([
                'name' => 'mysql',
                'driver' => 'mysql',
                'lost_connection_read_retries' => 3,
                'lost_connection_retry_backoff_ms' => 0,
            ], $config),
        );
    }

    public function reconnect()
    {
        $this->reconnectCount++;

        if ($this->reconnectFailMessages !== []) {
            throw new PDOException(array_shift($this->reconnectFailMessages));
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        if ($this->failMessages !== []) {
            $message = array_shift($this->failMessages);

            throw new QueryException(
                'mysql',
                $query,
                $this->prepareBindings($bindings),
                new PDOException($message),
            );
        }

        return ['recovered' => true];
    }
}
