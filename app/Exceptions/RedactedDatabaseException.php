<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\DatabaseExceptionLogService;
use PDOException;
use RuntimeException;
use SensitiveParameter;

/** Lets reporting callbacks see database failure metadata without the original exception. */
final class RedactedDatabaseException extends RuntimeException
{
    /** @var array{exception_class: class-string<PDOException>, exception_code: int|string|null, driver_code?: int} */
    public readonly array $logContext;

    public function __construct(#[SensitiveParameter] PDOException $exception)
    {
        $this->logContext = DatabaseExceptionLogService::context($exception);

        parent::__construct('Database operation failed.');
    }
}
