<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Data\McpErrorData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\VaultReadRetryException;
use Illuminate\Http\Request;
use Laravel\Mcp\Transport\JsonRpcResponse;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Returns a retry hint without querying a session, database, or Inertia shared props. */
final class DatabaseUnavailableResponse
{
    public const string MCP_ATTRIBUTE = 'instituta.mcp_database_unavailable';

    private const int RETRY_AFTER_SECONDS = 5;

    public static function retryAfterSeconds(): int
    {
        return self::RETRY_AFTER_SECONDS;
    }

    private const int JSON_RPC_ERROR = -32000;

    private const string MESSAGE = 'The database is temporarily unavailable. Try again later.';

    private const array MYSQL_DISCONNECT_CODES = [1053, 2002, 2003, 2006, 2013, 2055, 9001];

    public static function isDisconnect(Throwable $exception): bool
    {
        do {
            if ($exception instanceof VaultReadRetryException) {
                $exception = $exception->retryFailure;
            }

            if ($exception instanceof PDOException) {
                $state = $exception->errorInfo[0] ?? $exception->getCode();
                $driverCode = $exception->errorInfo[1] ?? $exception->getCode();

                if (in_array($state, ['08000', '08001', '08003', '08006', '08007', '57P01', '57P02', '57P03'], true)
                    || (is_numeric($driverCode) && in_array((int) $driverCode, self::MYSQL_DISCONNECT_CODES, true))) {
                    return true;
                }
            }

            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return false;
    }

    public static function render(Request $request): Response
    {
        $headers = ['Retry-After' => (string) self::RETRY_AFTER_SECONDS, 'Cache-Control' => 'no-store'];
        if ($request->is('mcp', 'mcp/*')) {
            $id = $request->input('id');

            return response()->json(JsonRpcResponse::error(
                is_int($id) || is_string($id) ? $id : null,
                self::JSON_RPC_ERROR,
                (new McpErrorData(ContractErrorCodeEnum::DatabaseUnavailable, retryAfterSeconds: self::RETRY_AFTER_SECONDS))->text(self::MESSAGE),
                (new McpErrorData(ContractErrorCodeEnum::DatabaseUnavailable, retryAfterSeconds: self::RETRY_AFTER_SECONDS))->toArray(),
            )->toArray(), 503, $headers);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE, 'error' => ContractErrorCodeEnum::RequestFailed->value], 503, $headers);
        }

        return response(self::MESSAGE, 503, [...$headers, 'Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
