<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/** Uses write-server load and pending buffer-pool writes to defer background maintenance. */
class SourceWritePressureService
{
    private const int RUNNING_THREAD_LIMIT = 8;

    private const int DIRTY_PAGE_PERCENT = 50;

    /** MySQL server memory, sort memory, connection count and resource limits. */
    private const array RESOURCE_ERROR_NUMBERS = [1037, 1038, 1040, 1041];

    public function isUnderPressure(): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return false;
        }

        // SHOW STATUS is available to the schema user. A full, clean buffer pool is normal.
        $status = array_column(DB::selectFromWriteConnection(
            "SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_running', 'Innodb_buffer_pool_pages_dirty', 'Innodb_buffer_pool_pages_total')",
        ), 'Value', 'Variable_name');
        $running = (int) ($status['Threads_running'] ?? 0);
        $dirty = (int) ($status['Innodb_buffer_pool_pages_dirty'] ?? 0);
        $total = (int) ($status['Innodb_buffer_pool_pages_total'] ?? 0);

        return $running >= self::RUNNING_THREAD_LIMIT
            || ($total > 0 && $dirty * 100 >= $total * self::DIRTY_PAGE_PERCENT);
    }

    public function isResourceLimit(Throwable $exception): bool
    {
        return $exception instanceof PDOException
            && in_array((int) ($exception->errorInfo[1] ?? 0), self::RESOURCE_ERROR_NUMBERS, true)
            && DB::getDriverName() === 'mysql';
    }
}
