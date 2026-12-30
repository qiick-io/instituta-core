<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** One report per MCP request whose database time budget ran out, raised from a single place. */
final class McpDatabaseBudgetExhaustedException extends RuntimeException
{
    private const string BUDGET_SERVICE_FILE = 'McpDatabaseBudgetService.php';

    private readonly ?string $firstRefusedAt;

    public function __construct(
        private readonly ?string $method,
        private readonly ?string $tool,
        private readonly int $refusedStatements,
        McpDatabaseTimeoutException $firstRefusal,
    ) {
        parent::__construct('The MCP database time budget ran out during a request.');
        $this->firstRefusedAt = self::applicationCaller($firstRefusal);
    }

    /** @return array<string, int|string|null> */
    public function context(): array
    {
        return [
            'mcp_method' => $this->method,
            'mcp_tool' => $this->tool,
            'refused_statements' => $this->refusedStatements,
            'first_refused_at' => $this->firstRefusedAt,
        ];
    }

    /** The application code that tried to start the first refused statement, as a relative path and line. */
    private static function applicationCaller(McpDatabaseTimeoutException $refusal): ?string
    {
        $applicationPath = app_path().DIRECTORY_SEPARATOR;
        foreach ($refusal->getTrace() as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, $applicationPath) && ! str_ends_with($file, self::BUDGET_SERVICE_FILE)) {
                return substr($file, strlen(base_path()) + 1).':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }
}
