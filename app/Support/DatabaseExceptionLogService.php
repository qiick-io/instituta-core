<?php

declare(strict_types=1);

namespace App\Support;

use PDOException;
use SensitiveParameter;
use Throwable;

/** Provides the database class and normalized codes that are safe to log. */
final class DatabaseExceptionLogService
{
    public static function cause(#[SensitiveParameter] Throwable $exception): ?PDOException
    {
        do {
            if ($exception instanceof PDOException) {
                return $exception;
            }

            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return null;
    }

    /** @return array{exception_class: class-string<PDOException>, exception_code: int|string|null, driver_code?: int} */
    public static function context(#[SensitiveParameter] PDOException $exception): array
    {
        $code = $exception->errorInfo[0] ?? $exception->getCode();
        $driverCode = $exception->errorInfo[1] ?? null;

        return [
            'exception_class' => $exception::class,
            'exception_code' => is_int($code) || (is_string($code) && preg_match('/\A[A-Z0-9]{5}\z/', $code) === 1) ? $code : null,
            ...(is_int($driverCode) ? ['driver_code' => $driverCode] : []),
        ];
    }
}
