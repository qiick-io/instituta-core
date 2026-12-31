<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Data\McpErrorData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Responses\DatabaseUnavailableResponse;
use App\Mcp\Servers\HttpBrainServer;
use App\Services\Mcp\McpDatabaseBudgetService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Transport\JsonRpcResponse;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Sets a short database budget before authentication, discovery and tool dispatch. */
final class LimitMcpDatabaseWorkMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        $budget = app(McpDatabaseBudgetService::class);
        $request->attributes->set(McpDatabaseBudgetService::REQUEST_ATTRIBUTE, $budget);

        try {
            $budget->limit(DB::connection());
            $response = $next($request);

            // MCP handles tool failures inside its transport. Upgrade a disconnect to a retryable HTTP response.
            if ($request->attributes->getBoolean(DatabaseUnavailableResponse::MCP_ATTRIBUTE)) {
                return DatabaseUnavailableResponse::render($request);
            }

            // Laravel's route pipeline renders middleware exceptions before returning here.
            if (isset($response->exception) && $response->exception instanceof Throwable
                && McpDatabaseTimeoutException::isDatabaseTimeout($response->exception)) {
                return $this->timeoutResponse($request);
            }

            return $response;
        } catch (Throwable $exception) {
            if (! McpDatabaseTimeoutException::isDatabaseTimeout($exception)) {
                throw $exception;
            }
            if ($exception instanceof PDOException) {
                $budget->recordStatementTimeout($exception);
            }

            return $this->timeoutResponse($request);
        } finally {
            $request->attributes->remove(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
            $request->attributes->remove(DatabaseUnavailableResponse::MCP_ATTRIBUTE);
            $budget->restore();
            self::reportExhaustion($budget, $request);
        }
    }

    /** The summary is diagnostics: a failing reporter must not replace the response or an exception in flight. */
    private static function reportExhaustion(McpDatabaseBudgetService $budget, Request $request): void
    {
        try {
            $exhaustion = $budget->exhaustion(...HttpBrainServer::reportLabels($request->input('method'), $request->input('params.name')));
            if ($exhaustion !== null) {
                report($exhaustion);
            }
        } catch (Throwable) {
            // Nothing else can carry the report when the reporter itself fails.
        }
    }

    private function timeoutResponse(Request $request): Response
    {
        $id = $request->input('id');
        $errorData = new McpErrorData(ContractErrorCodeEnum::DatabaseTimeout, retryAfterSeconds: McpDatabaseTimeoutException::RETRY_AFTER_SECONDS);
        $message = 'The MCP database time limit was reached. Narrow the request or try again later.';

        return response()->json(JsonRpcResponse::error(
            is_int($id) || is_string($id) ? $id : null,
            McpDatabaseTimeoutException::JSON_RPC_ERROR,
            $errorData->text($message),
            $errorData->toArray(),
        )->toArray(), 503, [
            'Retry-After' => (string) McpDatabaseTimeoutException::RETRY_AFTER_SECONDS,
            'Cache-Control' => 'no-store',
        ]);
    }
}
