<?php

declare(strict_types=1);

namespace App\Exceptions;

use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** One report for the database timeouts and budget refusals observed during an MCP request. */
final class McpDatabaseBudgetExhaustedException extends RuntimeException
{
    private const string BUDGET_SERVICE_FILE = 'McpDatabaseBudgetService.php';

    private readonly ?string $firstRefusedAt;

    private readonly ?string $firstStatementTimeoutAt;

    private readonly ?string $statementSqlState;

    private readonly ?int $statementDriverCode;

    public function __construct(
        private readonly ?string $method,
        private readonly ?string $tool,
        private readonly int $refusedStatements,
        private readonly int $statementTimeouts,
        ?McpDatabaseTimeoutException $firstRefusal,
        #[SensitiveParameter] ?PDOException $firstStatementTimeout,
    ) {
        parent::__construct('Database timeout during an MCP request.');
        $this->firstRefusedAt = self::applicationCaller($firstRefusal);
        $this->firstStatementTimeoutAt = self::applicationCaller($firstStatementTimeout);
        $sqlState = $firstStatementTimeout->errorInfo[0] ?? null;
        $driverCode = $firstStatementTimeout->errorInfo[1] ?? null;
        $this->statementSqlState = is_string($sqlState) && preg_match('/\A[A-Z0-9]{5}\z/', $sqlState) === 1 ? $sqlState : null;
        $this->statementDriverCode = is_int($driverCode) ? $driverCode : null;
    }

    /** @return array<string, int|string|null> */
    public function context(): array
    {
        return [
            'mcp_method' => $this->method,
            'mcp_tool' => $this->tool,
            'refused_statements' => $this->refusedStatements,
            'statement_timeouts' => $this->statementTimeouts,
            'first_refused_at' => $this->firstRefusedAt,
            'first_statement_timeout_at' => $this->firstStatementTimeoutAt,
            'statement_sqlstate' => $this->statementSqlState,
            'statement_driver_code' => $this->statementDriverCode,
        ];
    }

    /** The first application call site of a database interruption, as a relative path and line. */
    private static function applicationCaller(?Throwable $interruption): ?string
    {
        $applicationPath = app_path().DIRECTORY_SEPARATOR;
        foreach ($interruption?->getTrace() ?? [] as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, $applicationPath) && ! str_ends_with($file, self::BUDGET_SERVICE_FILE)) {
                return substr($file, strlen(base_path()) + 1).':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }
}
