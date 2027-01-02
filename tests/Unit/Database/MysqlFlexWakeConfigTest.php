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

const MYSQL_DISCONNECTS = [
    'gone away' => [2006, 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'],
    'lost connection' => [2013, 'SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query'],
];

function mysqlDisconnect(int $driverCode, string $message): PDOException
{
    $exception = new PDOException($message);
    $exception->errorInfo = ['HY000', $driverCode, $message];

    return $exception;
}

it('gives a read of a GET or HEAD request one reconnect after a wake delay', function (string $method, string $path, int $driverCode, string $message, bool $isRecovered): void {
    app()->instance('request', Request::create($path, $method));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = 'select id from gap_reports';
    $interruption = mysqlDisconnect($driverCode, $message);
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
})->with([
    'review page' => ['GET', '/review/gaps'],
    'graph page' => ['GET', '/graph'],
    'graph batch' => ['GET', '/graph/batch'],
    'head' => ['HEAD', '/graph'],
])->with(MYSQL_DISCONNECTS)->with(['recovered' => true, 'still down' => false]);

it('never replays a statement that is not a read of a GET or HEAD request', function (string $method, string $query, int $driverCode, string $message): void {
    app()->instance('request', Request::create('/graph', $method));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $pdo = Mockery::mock(PDO::class);
    // Laravel's own retry would prepare it a second time after reconnecting.
    $pdo->shouldReceive('prepare')->with($query)->once()->andThrow(mysqlDisconnect($driverCode, $message));
    $connection->setPdo($pdo);
    $connection->setReconnector(static fn () => throw new LogicException('Unexpected reconnect.'));

    expect(fn () => $connection->statement($query))->toThrow(QueryException::class)
        // The stale connection is dropped, so the next query connects again.
        ->and($connection->getRawPdo())->toBeNull();
    Sleep::assertNeverSlept();
})->with([
    'write of a GET' => ['GET', 'update gap_reports set status = ?'],
    'read of a POST' => ['POST', 'select id from gap_reports'],
    'read of an OPTIONS' => ['OPTIONS', 'select id from gap_reports'],
    'read of a TRACE' => ['TRACE', 'select id from gap_reports'],
    'locking read' => ['GET', 'select id from gap_reports for update'],
    'select into' => ['GET', 'select id into @gap from gap_reports'],
    'two statements' => ['GET', 'select 1; delete from gap_reports'],
])->with(MYSQL_DISCONNECTS);

it('does not retry a read inside a transaction', function (int $driverCode, string $message): void {
    app()->instance('request', Request::create('/graph'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = 'select id from gap_reports';
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('beginTransaction')->once()->andReturnTrue();
    $pdo->shouldReceive('prepare')->with($query)->once()->andThrow(mysqlDisconnect($driverCode, $message));
    $connection->setPdo($pdo);
    $connection->setReconnector(static fn () => throw new LogicException('Unexpected reconnect.'));
    $connection->beginTransaction();

    expect(fn () => $connection->selectOne($query))->toThrow(QueryException::class);
    Sleep::assertNeverSlept();
})->with(MYSQL_DISCONNECTS);
