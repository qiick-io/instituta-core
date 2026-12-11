<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;
use PDOException;
use RuntimeException;
use Throwable;

/** Identifies database interruptions without returning SQL or bindings to a client. */
final class McpDatabaseTimeoutException extends RuntimeException
{
    public const int JSON_RPC_ERROR = -32000;

    private const string POSTGRES_QUERY_CANCELED = '57014';

    private const int MYSQL_LOCK_WAIT_TIMEOUT = 1205;

    private const int MARIADB_STATEMENT_TIMEOUT = 1969;

    private const int MYSQL_STATEMENT_TIMEOUT = 3024;

    public static function isDatabaseTimeout(Throwable $exception): bool
    {
        return $exception instanceof self || ($exception instanceof PDOException
            && (($exception->errorInfo[0] ?? null) === self::POSTGRES_QUERY_CANCELED
                || in_array($exception->errorInfo[1] ?? null, [
                    self::MYSQL_LOCK_WAIT_TIMEOUT, self::MARIADB_STATEMENT_TIMEOUT, self::MYSQL_STATEMENT_TIMEOUT,
                ], true)));
    }

    public static function clientMessage(): string
    {
        return ContractErrorCodeEnum::RequestFailed->mcpText('The MCP database time limit was reached. Narrow the request or try again later.');
    }
}
