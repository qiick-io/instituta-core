<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use WeakMap;

/** Counts SQL before PDO executes it so oversized sync writes never reach the database. */
final class SourceSyncBudgetService
{
    public const int STATEMENT_BYTES = 2 * 1024 * 1024;

    public const int TRANSACTION_BYTES = 16 * 1024 * 1024;

    public const int TRANSACTION_STATEMENTS = 5_000;

    private const int BINDING_OVERHEAD_BYTES = 16;

    /** @var WeakMap<Connection, self>|null */
    private static ?WeakMap $budgets = null;

    private bool $isActive = false;

    private int $bytes = 0;

    private int $statements = 0;

    /**
     * The connection keeps one callback, active only inside a single sync transaction attempt.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public static function run(Closure $write): mixed
    {
        $connection = DB::connection();
        $budgets = self::$budgets ??= new WeakMap;
        if (! isset($budgets[$connection])) {
            $budget = $budgets[$connection] = new self;
            $connection->beforeExecuting($budget->reserve(...));
        }

        $budget = $budgets[$connection];
        if ($budget->isActive) {
            return $write();
        }

        $budget->isActive = true;
        $budget->bytes = 0;
        $budget->statements = 0;

        try {
            return $write();
        } finally {
            $budget->isActive = false;
        }
    }

    /** @param  array<array-key, mixed>  $bindings */
    private function reserve(string $sql, array $bindings, Connection $connection): void
    {
        if (! $this->isActive) {
            return;
        }

        $bytes = strlen($sql);
        foreach ($connection->prepareBindings($bindings) as $binding) {
            $bytes += self::BINDING_OVERHEAD_BYTES + (is_string($binding) ? strlen($binding) : 0);
        }

        if ($bytes > self::STATEMENT_BYTES) {
            throw new RuntimeException('The sync statement exceeds its 2 MiB SQL payload limit.');
        }

        $this->bytes += $bytes;
        $this->statements++;
        if ($this->bytes > self::TRANSACTION_BYTES || $this->statements > self::TRANSACTION_STATEMENTS) {
            throw new RuntimeException('The sync transaction exceeds its SQL payload or statement count limit.');
        }
    }
}
