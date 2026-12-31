<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\McpDatabaseTimeoutException;
use App\Services\Mcp\McpDatabaseBudgetService;
use Illuminate\Foundation\Exceptions\Handler;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Redacts database failures before Laravel sends them to loggers or collectors. */
final class DatabaseRedactingExceptionHandler extends Handler
{
    protected function reportThrowable(#[SensitiveParameter] Throwable $exception): void
    {
        $cause = $exception;
        while ($cause !== null && ! $cause instanceof PDOException) {
            $cause = $cause->getPrevious();
        }

        if ($cause instanceof PDOException) {
            $budget = $this->container->bound('request') ? request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE) : null;
            if ($budget instanceof McpDatabaseBudgetService && McpDatabaseTimeoutException::isDatabaseTimeout($cause)) {
                $budget->recordStatementTimeout($cause);

                return;
            }

            $state = $cause->errorInfo[0] ?? $cause->getCode();
            $driverCode = $cause->errorInfo[1] ?? null;
            $message = 'Database operation failed';
            if (is_string($state) && preg_match('/\A[A-Z0-9]{5}\z/', $state) === 1) {
                $message .= ' with SQLSTATE '.$state;
            }
            if (is_int($driverCode)) {
                $message .= ' (driver code '.$driverCode.')';
            }

            // Either exception's message or context could carry interpolated SQL, so retain neither as a cause.
            $exception = new RuntimeException($message.'.');
        }

        parent::reportThrowable($exception);
    }
}
