<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\DatabaseExceptionLogService;
use Illuminate\Routing\Route;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Lets reporting callbacks see database failure metadata without the original exception.
 *
 * The exception points at the first application frame of the failed query, so an issue tracker
 * groups and locates it by where it happened instead of by this handler. No SQL or bindings.
 */
final class RedactedDatabaseException extends RuntimeException
{
    /** @var array{exception_class: class-string<PDOException>, exception_code: int|string|null, driver_code?: int, reported_class?: class-string<Throwable>, origin_file: string, origin_line: int, route?: string} */
    public readonly array $logContext;

    public function __construct(#[SensitiveParameter] PDOException $exception, #[SensitiveParameter] ?Throwable $reported = null)
    {
        parent::__construct('Database operation failed.');

        [$this->file, $this->line] = self::origin($exception);
        $context = DatabaseExceptionLogService::context($exception);
        if ($reported !== null && $reported::class !== $context['exception_class']) {
            $context['reported_class'] = $reported::class;
        }
        $context['origin_file'] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $this->file);
        $context['origin_line'] = $this->line;
        $route = app()->bound('request') ? request()->route() : null;
        if ($route instanceof Route) {
            $context['route'] = $route->getName() ?? $route->uri();
        }

        $this->logContext = $context;
    }

    /** @return array{string, int} The first frame in application code, else where the driver threw. */
    private static function origin(PDOException $exception): array
    {
        $vendor = base_path('vendor').DIRECTORY_SEPARATOR;
        foreach ([['file' => $exception->getFile(), 'line' => $exception->getLine()], ...$exception->getTrace()] as $frame) {
            $file = $frame['file'] ?? null;
            if (is_string($file) && str_starts_with($file, base_path().DIRECTORY_SEPARATOR) && ! str_starts_with($file, $vendor)) {
                return [$file, (int) ($frame['line'] ?? 0)];
            }
        }

        return [$exception->getFile(), $exception->getLine()];
    }
}
