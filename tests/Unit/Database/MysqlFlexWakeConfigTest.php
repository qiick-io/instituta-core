<?php

declare(strict_types=1);

use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Tests\Support\RecordingMySqlConnection;

it('configures mysql and mariadb for a non-persistent PDO with a wake connect timeout', function (): void {
    $mysqlOptions = config('database.connections.mysql.options');
    $mariadbOptions = config('database.connections.mariadb.options');

    expect($mysqlOptions[PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($mysqlOptions[PDO::ATTR_TIMEOUT] ?? null)->toBe(15)
        ->and($mariadbOptions[PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($mariadbOptions[PDO::ATTR_TIMEOUT] ?? null)->toBe(15);
});

it('uses stock laravel mysql and mariadb connections', function (): void {
    expect(app('db')->connection('mysql'))->toBeInstanceOf(MySqlConnection::class)
        ->and(app('db')->connection('mysql'))->not->toBeInstanceOf(RecordingMySqlConnection::class)
        ->and(app('db')->connection('mariadb'))->toBeInstanceOf(MariaDbConnection::class);
});

it('takes laravel\'s single reconnect path after a lost connection', function (): void {
    $connection = new RecordingMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
    ];

    $result = $connection->select('select * from cache where `key` = ?', ['maintenance']);

    expect($result)->toBe(['recovered' => true])
        ->and($connection->reconnectCount)->toBe(1);
});

it('does not replay a write beyond laravel\'s single reconnect retry', function (): void {
    $connection = new RecordingMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
    ];

    expect(fn () => $connection->affectingStatement('update cache set value = ? where `key` = ?', ['1', 'k']))
        ->toThrow(QueryException::class);

    // Stock Laravel: one reconnect + one retry, then throw. No multi-retry loop.
    expect($connection->reconnectCount)->toBe(1)
        ->and($connection->failMessages)->toHaveCount(1);
});
