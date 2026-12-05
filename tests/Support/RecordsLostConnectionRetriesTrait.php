<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Mockery;
use PDO;
use PDOException;

/**
 * Shared recording hooks for resilient MySQL and MariaDB connection test doubles.
 */
trait RecordsLostConnectionRetriesTrait
{
    public int $reconnectCount = 0;

    /** @var list<string> */
    public array $failMessages = [];

    /** @var list<string> */
    public array $reconnectFailMessages = [];

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function defaultLostConnectionConfig(string $driver, array $config): array
    {
        return array_merge([
            'name' => $driver,
            'driver' => $driver,
            'lost_connection_retry' => true,
            'lost_connection_read_retries' => 3,
            'lost_connection_retry_backoff_ms' => 0,
            'lost_connection_retry_budget_ms' => 5_000,
        ], $config);
    }

    public function setTransactionLevelForTest(int $level): void
    {
        $this->transactions = $level;
    }

    /**
     * Attach a PDO double that reports an open raw transaction.
     */
    public function withRawTransactionOpen(): void
    {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('inTransaction')->andReturn(true);
        $this->setPdo($pdo);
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
            $pdoException = new PDOException($message);
            $driverCode = null;

            if (preg_match('/\b(2002|2003|2006|2013)\b/', $message, $matches) === 1) {
                $driverCode = (int) $matches[1];
            }

            $pdoException->errorInfo = [
                $driverCode === 2002 || $driverCode === 2003 ? 'HY000' : 'HY000',
                $driverCode,
                $message,
            ];

            throw new QueryException(
                $this->getName() ?? 'mysql',
                $query,
                $this->prepareBindings($bindings),
                $pdoException,
            );
        }

        return ['recovered' => true];
    }
}
