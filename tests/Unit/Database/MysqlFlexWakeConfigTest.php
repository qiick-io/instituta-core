<?php

declare(strict_types=1);

use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Sleep;
use Tests\Support\RecordingMySqlConnection;

it('configures mysql and mariadb for a non-persistent PDO with a wake connect timeout', function (): void {
    $mysqlOptions = config('database.connections.mysql.options');
    $mariadbOptions = config('database.connections.mariadb.options');

    expect($mysqlOptions[PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($mysqlOptions[PDO::ATTR_TIMEOUT] ?? null)->toBe(15)
        ->and($mariadbOptions[PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($mariadbOptions[PDO::ATTR_TIMEOUT] ?? null)->toBe(15);
});

it('uses laravel mysql and mariadb connection types', function (): void {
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

it('gives a Review select one reconnect when the driver reports 2013', function (bool $isRecovered): void {
    app()->instance('request', Request::create('/review/gaps'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = 'select id from gap_reports';
    $interruption = new PDOException('SQLSTATE[HY000]: General error: 2013');
    $interruption->errorInfo = ['HY000', 2013, ''];
    $stalePdo = Mockery::mock(PDO::class);
    $stalePdo->shouldReceive('prepare')->with($query)->once()->andThrow($interruption);
    $connection->setPdo($stalePdo);
    $replacementPdo = Mockery::mock(PDO::class);
    $reconnectCount = 0;
    $connection->setReconnector(static function () use ($connection, $replacementPdo, &$reconnectCount): void {
        $reconnectCount++;
        $connection->setPdo($replacementPdo);
    });

    if ($isRecovered) {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('setFetchMode')->once()->andReturnTrue();
        $statement->shouldReceive('execute')->once()->andReturnTrue();
        $statement->shouldReceive('fetchAll')->once()->andReturn([(object) ['id' => 'recovered']]);
        $replacementPdo->shouldReceive('prepare')->with($query)->once()->andReturn($statement);
        expect($connection->selectOne($query)?->id)->toBe('recovered');
    } else {
        $replacementPdo->shouldReceive('prepare')->with($query)->once()->andThrow($interruption);
        expect(fn () => $connection->selectOne($query))->toThrow(QueryException::class);
    }

    expect($reconnectCount)->toBe(1);
    Sleep::assertSleptTimes(1);
})->with([true, false]);

it('does not add a Review retry for writes or from inside a transaction', function (bool $isInTransaction): void {
    app()->instance('request', Request::create('/review/gaps'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = $isInTransaction ? 'select id from gap_reports' : 'update gap_reports set status = ?';
    $interruption = new PDOException('SQLSTATE[HY000]: General error: 2013');
    $interruption->errorInfo = ['HY000', 2013, ''];
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->with($query)->once()->andThrow($interruption);
    $connection->setPdo($pdo);
    $connection->setReconnector(static fn () => throw new LogicException('Unexpected reconnect.'));

    if ($isInTransaction) {
        $pdo->shouldReceive('beginTransaction')->once()->andReturnTrue();
        $connection->beginTransaction();
        expect(fn () => $connection->selectOne($query))->toThrow(QueryException::class);
    } else {
        expect(fn () => $connection->update($query, ['dismissed']))->toThrow(QueryException::class);
    }

    Sleep::assertNeverSlept();
})->with([true, false]);
