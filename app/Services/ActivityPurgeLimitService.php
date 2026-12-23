<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Bounds how long the scheduled activity purge holds the scheduler, as in excubia-app.
 * laravel-audit checks its time only after the first delete and cannot stop a blocked statement,
 * so this starts no statement past the deadline and gives each one short database timeouts.
 *
 * shortcut: MySQL has no time limit for a running DELETE, only for its lock waits, and a statement
 * retried after a lost connection runs without the session limits. Move this into the package when
 * it checks its time before every statement.
 */
final class ActivityPurgeLimitService
{
    /** Time past the package's budget, so that it normally stops by itself and returns its counts. */
    private const int GRACE_SECONDS = 5;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** Lock waits end after 5 seconds and statements after 10. On MySQL the latter covers only SELECT. */
    private const array SESSION_LIMITS = [
        'mysql' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_execution_time' => '10000'],
        'pgsql' => ['lock_timeout' => '5s', 'statement_timeout' => '10s'],
    ];

    /** MySQL lock wait and statement timeouts. */
    private const array TIMEOUT_ERROR_CODES = [1205, 3024];

    /** PostgreSQL statement and lock timeouts. */
    private const array TIMEOUT_SQL_STATES = ['57014', '55P03'];

    /** @var Closure(): (int|float) */
    private readonly Closure $monotonicNanoseconds;

    /** @param (Closure(): (int|float))|null $monotonicNanoseconds */
    public function __construct(?Closure $monotonicNanoseconds = null)
    {
        $this->monotonicNanoseconds = $monotonicNanoseconds ?? static fn (): int|float => hrtime(true);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     *
     * @throws ActivityPurgeStoppedException when the work reached its deadline or a database timeout
     */
    public function run(Closure $work): mixed
    {
        $connection = (new Activity)->getConnection();
        $isRunning = true;
        /** @var array<string, string>|null $originalSettings null while the session has its own limits */
        $originalSettings = null;
        $this->limitActivityStatements($connection, $isRunning, $originalSettings);

        try {
            return $work();
        } catch (QueryException $failure) {
            throw $this->isTimeout($failure)
                ? new ActivityPurgeStoppedException('The activity purge stopped at a database timeout. The next run continues.', previous: $failure)
                : $failure;
        } finally {
            $isRunning = false;
            $this->restoreSession($connection, $originalSettings ?? []);
        }
    }

    /**
     * Applies the deadline and the session limits to statements on the activity table only. The
     * database cache can share this connection: a limit that failed the release of the purge lock
     * would leave it held for 24 hours.
     *
     * Laravel cannot unregister the hook, so it stays inert once `$isRunning` is false.
     *
     * @param  array<string, string>|null  $originalSettings
     */
    private function limitActivityStatements(Connection $connection, bool &$isRunning, ?array &$originalSettings): void
    {
        // The quoted name as the target of the statement: neither a lock table such as
        // activity_log_locks nor a schema with the name of the table matches. PostgreSQL also
        // tells "ACTIVITY_LOG" apart, so only the keywords ignore case.
        $table = $connection->getQueryGrammar()->wrapTable((new Activity)->getTable());
        $activityTarget = '/\b(?i:from|into|update|join) '.preg_quote($table, '/').'(?!\.)/';
        $deadline = ($this->monotonicNanoseconds)()
            + (config()->integer('audit.prune.max_seconds_per_run') + self::GRACE_SECONDS) * self::NANOSECONDS_PER_SECOND;

        $connection->beforeExecuting(function (string $query) use ($connection, &$isRunning, &$originalSettings, $activityTarget, $deadline): void {
            if (! $isRunning) {
                return;
            }

            $isActivityStatement = preg_match($activityTarget, $query) === 1;

            if ($isActivityStatement && ($this->monotonicNanoseconds)() >= $deadline) {
                throw new ActivityPurgeStoppedException('The activity purge stopped at its time limit. The next run continues.');
            }

            if ($isActivityStatement === ($originalSettings !== null)) {
                return;
            }

            // The statements that change the session run through this hook too.
            $isRunning = false;

            try {
                if ($isActivityStatement) {
                    // Kept before the change, so that a failure halfway is still undone.
                    $originalSettings = $this->readSession($connection);
                    $this->setSession($connection, self::SESSION_LIMITS[$connection->getDriverName()] ?? []);
                } else {
                    $this->restoreSession($connection, $originalSettings ?? []);
                    $originalSettings = null;
                }
            } finally {
                $isRunning = true;
            }
        });
    }

    /** @return array<string, string> the values to restore */
    private function readSession(Connection $connection): array
    {
        $isPostgres = $connection->getDriverName() === 'pgsql';
        $settings = [];

        foreach (array_keys(self::SESSION_LIMITS[$connection->getDriverName()] ?? []) as $name) {
            $value = $connection->scalar($isPostgres ? "select current_setting('{$name}')" : "select @@session.{$name}", useReadPdo: false);
            $settings[$name] = is_scalar($value) ? (string) $value : '0';
        }

        return $settings;
    }

    /** @param array<string, string> $originalSettings */
    private function restoreSession(Connection $connection, array $originalSettings): void
    {
        try {
            $this->setSession($connection, $originalSettings);
        } catch (Throwable $failure) {
            // A session that keeps the short limits must not serve other work. Disconnect first:
            // reporting can fail too, and must not hide why the purge failed.
            $connection->disconnect();
            rescue(static fn () => report($failure), report: false);
        }
    }

    /** @param array<string, string> $settings */
    private function setSession(Connection $connection, array $settings): void
    {
        foreach ($settings as $name => $value) {
            $connection->statement($connection->getDriverName() === 'pgsql'
                ? "set session {$name} = '{$value}'"
                : "set session {$name} = {$value}");
        }
    }

    private function isTimeout(QueryException $failure): bool
    {
        return in_array($failure->errorInfo[1] ?? null, self::TIMEOUT_ERROR_CODES, true)
            || in_array($failure->errorInfo[0] ?? null, self::TIMEOUT_SQL_STATES, true);
    }
}
