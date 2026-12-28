<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Responses\DatabaseUnavailableResponse;
use App\Services\Mcp\McpDatabaseBudgetService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Sets a short database budget before authentication, discovery and tool dispatch. */
final class LimitMcpDatabaseWorkMiddleware
{
    private const string PROTOCOL_NAME_PATTERN = '/\A[A-Za-z0-9_\/.-]{1,64}\z/';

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

            return $this->timeoutResponse($request);
        } finally {
            $request->attributes->remove(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
            $request->attributes->remove(DatabaseUnavailableResponse::MCP_ATTRIBUTE);
            $budget->restore();
            $exhaustion = $budget->exhaustion(self::protocolName($request->input('method')), self::protocolName($request->input('params.name')));
            if ($exhaustion !== null) {
                report($exhaustion);
            }
        }
    }

    /** Client input reaches the report only when it looks like a method or tool name. */
    private static function protocolName(mixed $name): ?string
    {
        return is_string($name) && preg_match(self::PROTOCOL_NAME_PATTERN, $name) === 1 ? $name : null;
    }

    private function timeoutResponse(Request $request): Response
    {
        $id = $request->input('id');

        return response()->json(JsonRpcResponse::error(
            is_int($id) || is_string($id) ? $id : null,
            McpDatabaseTimeoutException::JSON_RPC_ERROR,
            McpDatabaseTimeoutException::clientMessage(),
        )->toArray(), 503);
    }
}
