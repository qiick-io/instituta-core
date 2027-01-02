<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Exceptions\RedactedDatabaseException;
use App\Services\Mcp\McpDatabaseBudgetService;
use Illuminate\Foundation\Exceptions\Handler;
use SensitiveParameter;
use Throwable;

/** Redacts database failures before Laravel sends them to loggers or collectors. */
final class DatabaseRedactingExceptionHandler extends Handler
{
    protected function reportThrowable(#[SensitiveParameter] Throwable $exception): void
    {
        $cause = DatabaseExceptionLogService::cause($exception);
        if ($cause !== null) {
            $budget = $this->container->bound('request') ? request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE) : null;
            if ($budget instanceof McpDatabaseBudgetService && McpDatabaseTimeoutException::isDatabaseTimeout($cause)) {
                $budget->recordStatementTimeout($cause);

                return;
            }

            $exception = new RedactedDatabaseException($cause, $exception);
        }

        parent::reportThrowable($exception);
    }

    /** @return array<array-key, mixed> */
    protected function buildExceptionContext(Throwable $exception): array
    {
        return $exception instanceof RedactedDatabaseException
            ? $exception->logContext
            : parent::buildExceptionContext($exception);
    }
}
