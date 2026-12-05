<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use PDOException;
use RuntimeException;

/**
 * Records Laravel's stock lost-connection reconnect path without opening MySQL.
 */
final class RecordingMySqlConnection extends MySqlConnection
{
    public int $reconnectCount = 0;

    /** @var list<string> */
    public array $failMessages = [];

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
            ], $config),
        );
    }

    public function reconnect()
    {
        $this->reconnectCount++;

        return true;
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        if ($this->failMessages !== []) {
            $message = array_shift($this->failMessages);
            $pdoException = new PDOException($message);
            $pdoException->errorInfo = ['HY000', 2006, $message];

            throw new QueryException(
                'mysql',
                $query,
                $this->prepareBindings($bindings),
                $pdoException,
            );
        }

        return ['recovered' => true];
    }
}
