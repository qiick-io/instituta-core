<?php

declare(strict_types=1);

use App\Database\ResilientMySqlConnection;
use Illuminate\Database\QueryException;
use Tests\Support\RecordingResilientMySqlConnection;

it('retries a lost connection on a select until the cluster answers', function (): void {
    $connection = new RecordingResilientMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
    ];

    $result = $connection->select('select * from cache where `key` = ?', ['maintenance']);

    expect($result)->toBe(['recovered' => true])
        ->and($connection->reconnectCount)->toBe(2)
        ->and($connection->failMessages)->toBe([]);
});

it('retries when reconnect itself fails while the flex cluster wakes', function (): void {
    $connection = new RecordingResilientMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
    ];
    $connection->reconnectFailMessages = [
        'SQLSTATE[HY000] [2002] Connection refused',
        'SQLSTATE[HY000] [2002] Connection timed out',
    ];

    $result = $connection->select('select 1');

    expect($result)->toBe(['recovered' => true])
        ->and($connection->reconnectCount)->toBe(3);
});

it('does not multi-retry a non-idempotent write after a lost connection', function (): void {
    $connection = new RecordingResilientMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
    ];

    expect(fn () => $connection->affectingStatement('update cache set value = ? where `key` = ?', ['1', 'k']))
        ->toThrow(QueryException::class);

    // One stock reconnect retry only; a read would have continued and drained the rest.
    expect($connection->reconnectCount)->toBe(1)
        ->and($connection->failMessages)->toHaveCount(1);
});

it('does not retry errors that are not lost connections', function (): void {
    $connection = new RecordingResilientMySqlConnection;
    $connection->failMessages = [
        'SQLSTATE[42S02]: Base table or view not found: 1146 Table cache missing',
    ];

    expect(fn () => $connection->select('select 1'))
        ->toThrow(QueryException::class);

    expect($connection->reconnectCount)->toBe(0);
});

it('registers the resilient mysql connection resolver in the application', function (): void {
    $connection = app('db')->connection('mysql');

    expect($connection)->toBeInstanceOf(ResilientMySqlConnection::class);
});
