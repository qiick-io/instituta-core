<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../scripts/performance/database.php';

/** Use Laravel's real connection metadata while making any attempt to open PDO fail. */
function stubPerformanceDatabaseConnection(array $configuration = []): Connection
{
    $connection = new Connection(
        static fn (): never => throw new LogicException('The fixture guard must run before opening PDO.'),
        $configuration['database'] ?? 'instituta_perf_guard_test',
        '',
        $configuration + ['driver' => 'mysql', 'host' => '127.0.0.1'],
    );

    DB::shouldReceive('connection')->once()->andReturn($connection);

    return $connection;
}

it('accepts a dedicated loopback MySQL fixture in the testing environment', function (): void {
    $connection = stubPerformanceDatabaseConnection();

    expect(performanceDatabase())->toBe($connection);
});

it('rejects unsafe benchmark database configuration before opening PDO', function (string $environment, array $configuration): void {
    $this->app->instance('env', $environment);
    stubPerformanceDatabaseConnection($configuration);

    expect(fn () => performanceDatabase())->toThrow(RuntimeException::class, 'Use APP_ENV=testing and a dedicated loopback MySQL database');
})->with([
    'production environment' => ['production', []],
    'non-MySQL driver' => ['testing', ['driver' => 'sqlite']],
    'remote host' => ['testing', ['host' => 'database.example.invalid']],
    'nonliteral loopback host' => ['testing', ['host' => 'localhost']],
    'Unix socket' => ['testing', ['unix_socket' => '/tmp/mysql.sock']],
    'read replica' => ['testing', ['read' => ['host' => '127.0.0.1']]],
    'separate write connection' => ['testing', ['write' => ['host' => '127.0.0.1']]],
    'ordinary application test database' => ['testing', ['database' => 'instituta_core']],
    'empty fixture suffix' => ['testing', ['database' => 'instituta_perf_']],
]);
