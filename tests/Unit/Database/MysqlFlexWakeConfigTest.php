<?php

declare(strict_types=1);

use App\Database\ReadRecoveringMySqlConnection;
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
    'advisory lock' => ['GET', 'SELECT GET_LOCK(?, 0) AS acquired'],
    'lock release' => ['GET', 'SELECT RELEASE_LOCK(?)'],
    'sleep' => ['GET', 'select sleep(1)'],
    'quoted stored function' => ['GET', 'select `instituta`.`touch_item`(1)'],
])->with(MYSQL_DISCONNECTS);

it('retries only selects whose calls are known to be side-effect free', function (string $query, bool $isReadOnly): void {
    expect(ReadRecoveringMySqlConnection::isReadOnly($query))->toBe($isReadOnly);
})->with([
    'plain read' => ['select * from `items` where `items`.`id` in (?, ?) and lower(`title`) like ? limit 1', true],
    'aggregate' => ['select count(*) as aggregate from `items`', true],
    'window function' => ['select row_number() over (partition by `area` order by `id`) from `items`', true],
    'wording in a literal' => ["select id from items where note = 'get_lock(x); delete'", true],
    'is free lock' => ['select is_free_lock(?)', false],
    'benchmark' => ['select benchmark(1000, md5(1))', false],
    'unknown function' => ['select refresh_counts() from items', false],
    'stored function named like a built-in' => ['select instituta.count(id) from items', false],
    'quoted stored function named like a built-in' => ['select `instituta` . `count` (id) from items', false],
    'session variable assignment' => ['select @total := count(*) from items', false],
    'select into a session variable' => ['select id into @gap from items', false],
    'session variable read' => ['select @gap', false],
    'at sign in a literal' => ["select id from users where email = 'owner@example.test'", true],
]);

it('decides by the driver code alone when the driver reports one', function (): void {
    app()->instance('request', Request::create('/graph'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = 'select id from gap_reports';
    $message = "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'instituta.server has gone away' doesn't exist";
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->with($query)->once()->andThrow(mysqlDisconnect(1146, $message));
    $connection->setPdo($pdo);
    $connection->setReconnector(static fn () => throw new LogicException('Unexpected reconnect.'));

    expect(fn () => $connection->selectOne($query))->toThrow(QueryException::class)
        ->and($connection->getRawPdo())->toBe($pdo);
    Sleep::assertNeverSlept();
});

it('falls back to the driver message only when the driver reports no code', function (): void {
    app()->instance('request', Request::create('/graph'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = 'select id from gap_reports';
    $interruption = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    $stalePdo = Mockery::mock(PDO::class);
    $stalePdo->shouldReceive('prepare')->with($query)->once()->andThrow($interruption);
    $connection->setPdo($stalePdo);
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('setFetchMode')->once()->andReturnTrue();
    $statement->shouldReceive('execute')->once()->andReturnTrue();
    $statement->shouldReceive('fetchAll')->once()->andReturn([(object) ['id' => 'recovered']]);
    $replacementPdo = Mockery::mock(PDO::class);
    $replacementPdo->shouldReceive('prepare')->with($query)->once()->andReturn($statement);
    $connection->setReconnector(static fn () => $connection->setPdo($replacementPdo));

    expect($connection->selectOne($query)?->id)->toBe('recovered');
    Sleep::assertSleptTimes(1);
});

it('does not treat a failure as a lost connection because its SQL contains the wording', function (): void {
    app()->instance('request', Request::create('/graph'));
    Sleep::fake();
    $connection = app('db')->connection('mysql');
    $query = "select 'MySQL server has gone away' as note from missing_table";
    $message = "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'instituta.missing_table' doesn't exist";
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->with($query)->once()->andThrow(mysqlDisconnect(1146, $message));
    $connection->setPdo($pdo);
    $connection->setReconnector(static fn () => throw new LogicException('Unexpected reconnect.'));

    expect(fn () => $connection->selectOne($query))->toThrow(QueryException::class)
        ->and($connection->getRawPdo())->toBe($pdo);
    Sleep::assertNeverSlept();
});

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
