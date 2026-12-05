<?php

declare(strict_types=1);

use App\Database\ResilientMariaDbConnection;
use App\Database\ResilientMySqlConnection;
use Illuminate\Database\QueryException;
use PDO;
use Tests\Support\RecordingResilientMariaDbConnection;
use Tests\Support\RecordingResilientMySqlConnection;

/**
 * @return array<string, class-string>
 */
function resilientRecordingConnections(): array
{
    return [
        'mysql' => RecordingResilientMySqlConnection::class,
        'mariadb' => RecordingResilientMariaDbConnection::class,
    ];
}

foreach (resilientRecordingConnections() as $driver => $connectionClass) {
    it("retries a lost {$driver} select until the cluster answers", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        $result = $connection->select('select * from cache where `key` = ?', ['maintenance']);

        expect($result)->toBe(['recovered' => true])
            ->and($connection->reconnectCount)->toBe(2)
            ->and($connection->failMessages)->toBe([]);
    });

    it("retries a lost {$driver} show while reconnect fails during wake", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];
        $connection->reconnectFailMessages = [
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] Connection timed out',
        ];

        $result = $connection->select('show tables');

        expect($result)->toBe(['recovered' => true])
            ->and($connection->reconnectCount)->toBe(3);
    });

    it("never replays a {$driver} write after a lost connection", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        expect(fn () => $connection->affectingStatement('update cache set value = ? where `key` = ?', ['1', 'k']))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0)
            ->and($connection->failMessages)->toHaveCount(1);
    });

    it("refuses to retry a {$driver} locking select", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        expect(fn () => $connection->select('select * from cache where `key` = ? for update', ['k']))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0);
    });

    it("refuses to retry a {$driver} select inside a Laravel transaction", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->setTransactionLevelForTest(1);
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        expect(fn () => $connection->select('select 1'))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0);
    });

    it("refuses to retry a {$driver} select inside a raw PDO transaction", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('inTransaction')->andReturn(true);
        $connection->setPdo($pdo);
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        expect(fn () => $connection->select('select 1'))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0);
    });

    it("refuses to retry a {$driver} select after session state was set", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->statement('set @wake_probe = 1');
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];

        expect(fn () => $connection->select('select @wake_probe'))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0);
    });

    it("stops {$driver} retries when the wall-clock budget is spent", function () use ($connectionClass): void {
        $connection = new $connectionClass([
            'lost_connection_read_retries' => 10,
            'lost_connection_retry_backoff_ms' => 50,
            'lost_connection_retry_budget_ms' => 40,
        ]);
        $connection->failMessages = [
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ];
        $connection->reconnectFailMessages = [
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] Connection refused',
        ];

        $started = hrtime(true);

        expect(fn () => $connection->select('select 1'))
            ->toThrow(QueryException::class);

        $elapsedMilliseconds = (hrtime(true) - $started) / 1_000_000;

        expect($connection->reconnectCount)->toBeLessThan(10)
            ->and($elapsedMilliseconds)->toBeLessThan(500);
    });

    it("does not retry non-lost {$driver} errors", function () use ($connectionClass): void {
        $connection = new $connectionClass;
        $connection->failMessages = [
            'SQLSTATE[42S02]: Base table or view not found: 1146 Table cache missing',
        ];

        expect(fn () => $connection->select('select 1'))
            ->toThrow(QueryException::class);

        expect($connection->reconnectCount)->toBe(0);
    });
}

it('registers the resilient mysql and mariadb connection resolvers', function (): void {
    expect(app('db')->connection('mysql'))->toBeInstanceOf(ResilientMySqlConnection::class)
        ->and(app('db')->connection('mariadb'))->toBeInstanceOf(ResilientMariaDbConnection::class);
});
