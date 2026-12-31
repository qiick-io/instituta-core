<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Exceptions\McpDatabaseBudgetExhaustedException;
use App\Exceptions\McpDatabaseTimeoutException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use PDO;
use PDOException;
use SensitiveParameter;
use WeakMap;

/** Applies database limits only while a remote MCP request is dispatching. */
final class McpDatabaseBudgetService
{
    public const string REQUEST_ATTRIBUTE = 'instituta.mcp_database_budget';

    // Leave room under the 20-second gateway timeout for the last statement and response.
    private const int QUERY_START_WINDOW_NANOSECONDS = 10_000_000_000;

    private const int STATEMENT_LIMIT_MILLISECONDS = 8000;

    private const int MYSQL_LOCK_LIMIT_SECONDS = 2;

    // Reserve time to start the audit and quota statements after the last optional query.
    private const int OPTIONAL_AUDIT_RESERVE_NANOSECONDS = 3_000_000_000;

    private const int OPTIONAL_STATEMENT_LIMIT_MILLISECONDS = 2000;

    private readonly float $deadline;

    /** @var Closure(): (int|float) */
    private readonly Closure $monotonicNanoseconds;

    /** @var WeakMap<Connection, true>|null */
    private static ?WeakMap $watchedConnections = null;

    /** @var array<int, array{Connection, PDO, string, string, string}> */
    private array $sessionRestores = [];

    private bool $isOptionalWork = false;

    private int $refusedStatements = 0;

    private int $statementTimeouts = 0;

    /** @var WeakMap<PDOException, true>|null */
    private ?WeakMap $recordedStatementTimeouts = null;

    private ?McpDatabaseTimeoutException $firstRefusal = null;

    private ?PDOException $firstStatementTimeout = null;

    /** @param (Closure(): (int|float))|null $monotonicNanoseconds */
    public function __construct(?Closure $monotonicNanoseconds = null)
    {
        $this->monotonicNanoseconds = $monotonicNanoseconds ?? static fn (): int|float => hrtime(true);
        $this->deadline = ($this->monotonicNanoseconds)() + self::QUERY_START_WINDOW_NANOSECONDS;
    }

    /** Applies to new PDOs too when Laravel reconnects after a lost connection. */
    public function limit(Connection $connection): void
    {
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        $this->assertCanStartQuery();
        $this->watch($connection);

        $writePdo = $connection->getPdo();
        $readPdo = $connection->getReadPdo();
        $isMariaDb = $connection instanceof MySqlConnection && $connection->isMaria();

        foreach ($writePdo === $readPdo ? [$writePdo] : [$writePdo, $readPdo] as $pdo) {
            $id = spl_object_id($pdo);

            if (isset($this->sessionRestores[$id])) {
                continue;
            }

            [$apply, $optional, $restore] = $driver === 'pgsql'
                ? $this->postgresSettings($pdo)
                : $this->mysqlSettings($pdo, $isMariaDb);

            $this->sessionRestores[$id] = [$connection, $pdo, $apply, $optional, $restore];
            $pdo->exec($this->isOptionalWork ? $optional : $apply);
        }
    }

    /** Keep optional reads and claims within an earlier query-start window and a shorter statement limit. */
    public function beginOptionalWork(): void
    {
        if ($this->sessionRestores === []) {
            return;
        }

        if ($this->isPastOptionalCutoff(($this->monotonicNanoseconds)())) {
            throw new McpDatabaseTimeoutException;
        }

        $this->isOptionalWork = true;
        $this->applyWorkLimits();
    }

    /** Restore the regular limits before the mandatory audit starts. */
    public function endOptionalWork(): void
    {
        if (! $this->isOptionalWork) {
            return;
        }

        $this->isOptionalWork = false;
        $this->applyWorkLimits();
    }

    private function applyWorkLimits(): void
    {
        foreach ($this->sessionRestores as [$connection, $pdo, $required, $optional]) {
            if ($pdo === $connection->getRawPdo() || $pdo === $connection->getRawReadPdo()) {
                $pdo->exec($this->isOptionalWork ? $optional : $required);
            }
        }
    }

    /** Restore the connection's previous limits before a long-lived worker can reuse it. */
    public function restore(): void
    {
        foreach ($this->sessionRestores as [$connection, $pdo, , , $restore]) {
            if ($pdo !== $connection->getRawPdo() && $pdo !== $connection->getRawReadPdo()) {
                continue;
            }

            try {
                $pdo->exec($restore);
            } catch (PDOException) {
                $connection->disconnect();
            }
        }
    }

    /** Deduplicate a statement failure that recovery code and the exception handler both observe. */
    public function recordStatementTimeout(#[SensitiveParameter] PDOException $failure): void
    {
        $timeout = McpDatabaseTimeoutException::statementTimeout($failure);
        if ($timeout === null) {
            return;
        }

        $this->recordedStatementTimeouts ??= new WeakMap;
        if (isset($this->recordedStatementTimeouts[$timeout])) {
            return;
        }

        $this->recordedStatementTimeouts[$timeout] = true;
        $this->statementTimeouts++;
        $this->firstStatementTimeout ??= $timeout;
    }

    /** One summary per request keeps repeated refusals or timeouts together in the exception monitor. */
    public function exhaustion(?string $method, ?string $tool): ?McpDatabaseBudgetExhaustedException
    {
        return $this->firstRefusal === null && $this->firstStatementTimeout === null ? null
            : new McpDatabaseBudgetExhaustedException($method, $tool, $this->refusedStatements, $this->statementTimeouts, $this->firstRefusal, $this->firstStatementTimeout);
    }

    private function watch(Connection $connection): void
    {
        self::$watchedConnections ??= new WeakMap;

        if (isset(self::$watchedConnections[$connection])) {
            return;
        }

        $connection->beforeExecuting(static function (): void {
            $budget = app()->bound('request') ? request()->attributes->get(self::REQUEST_ATTRIBUTE) : null;

            if ($budget instanceof self) {
                $budget->assertCanStartQuery();
            }
        });
        self::$watchedConnections[$connection] = true;
    }

    private function assertCanStartQuery(): void
    {
        $now = ($this->monotonicNanoseconds)();
        if ($now >= $this->deadline) {
            $refusal = new McpDatabaseTimeoutException;
            $this->refusedStatements++;
            $this->firstRefusal ??= $refusal;

            throw $refusal;
        }

        if ($this->isOptionalWork && $this->isPastOptionalCutoff($now)) {
            throw new McpDatabaseTimeoutException;
        }
    }

    private function isPastOptionalCutoff(int|float $now): bool
    {
        return $now >= $this->deadline - self::OPTIONAL_AUDIT_RESERVE_NANOSECONDS;
    }

    /** @return array{string, string, string} */
    private function postgresSettings(PDO $pdo): array
    {
        $setting = $pdo->query("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'");
        $previousLimit = $setting === false ? 0 : (int) $setting->fetchColumn();
        $limit = $previousLimit > 0 ? min($previousLimit, self::STATEMENT_LIMIT_MILLISECONDS) : self::STATEMENT_LIMIT_MILLISECONDS;

        $optionalLimit = min($limit, self::OPTIONAL_STATEMENT_LIMIT_MILLISECONDS);

        return [
            "SET SESSION statement_timeout = $limit",
            "SET SESSION statement_timeout = $optionalLimit",
            "SET SESSION statement_timeout = $previousLimit",
        ];
    }

    /** @return array{string, string, string} */
    private function mysqlSettings(PDO $pdo, bool $isMariaDb): array
    {
        // MySQL's SELECT timeout does not cover locking reads and row or metadata lock waits.
        $variable = $isMariaDb ? 'max_statement_time' : 'max_execution_time';
        $maximum = $isMariaDb ? self::STATEMENT_LIMIT_MILLISECONDS / 1000 : self::STATEMENT_LIMIT_MILLISECONDS;
        $settings = $pdo->query("SELECT @@SESSION.$variable, @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout");
        $previous = $settings === false ? false : $settings->fetch(PDO::FETCH_NUM);
        assert(is_array($previous));

        $oldLimit = (float) $previous[0];
        $oldRowLock = (int) $previous[1];
        $oldMetadataLock = (int) $previous[2];
        $limit = $oldLimit > 0 ? min($oldLimit, $maximum) : $maximum;
        $optionalLimit = min($limit, $isMariaDb ? self::OPTIONAL_STATEMENT_LIMIT_MILLISECONDS / 1000 : self::OPTIONAL_STATEMENT_LIMIT_MILLISECONDS);
        $rowLock = min($oldRowLock, self::MYSQL_LOCK_LIMIT_SECONDS);
        $metadataLock = min($oldMetadataLock, self::MYSQL_LOCK_LIMIT_SECONDS);
        $statement = "SET SESSION $variable = %s, SESSION innodb_lock_wait_timeout = %d, SESSION lock_wait_timeout = %d";

        return [
            sprintf($statement, $isMariaDb ? sprintf('%.6F', $limit) : (string) (int) $limit, $rowLock, $metadataLock),
            sprintf($statement, $isMariaDb ? sprintf('%.6F', $optionalLimit) : (string) (int) $optionalLimit, $rowLock, $metadataLock),
            sprintf($statement, $isMariaDb ? sprintf('%.6F', $oldLimit) : (string) (int) $oldLimit, $oldRowLock, $oldMetadataLock),
        ];
    }
}
