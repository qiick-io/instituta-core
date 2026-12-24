<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Parallel requests of one client when its rate limit window has just expired: all of them delete
 * the old row and insert the new one, and InnoDB rolls some back as deadlock victims. None of
 * them may fail.
 *
 * Runs on PostgreSQL and MySQL only: SQLite has a single writer, so it cannot race.
 */
beforeEach(function (): void {
    if (! in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true) || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs PostgreSQL or MySQL row locks and pcntl.');
    }
});

afterEach(function (): void {
    if (in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        Cache::store('database')->flush();
    }
});

test('parallel requests in an expired rate limit window all pass the limiter without an error', function (): void {
    $processes = 8;
    $rounds = 15;
    $secondsBetweenRounds = 0.1;
    $store = Cache::store('database')->getStore();

    foreach (range(1, $rounds) as $round) {
        $store->putMany(["client-{$round}" => 1, "client-{$round}:timer" => 1], -10);
    }

    $startsAt = microtime(true) + 1;
    $outcomeFile = tempnam(sys_get_temp_dir(), 'instituta-rate-limit-race-');
    $processIds = [];

    foreach (range(1, $processes) as $process) {
        $processId = pcntl_fork();

        if ($processId === 0) {
            // Keep the inherited connection object alive: closing it would end the
            // parent's session, which shares the socket.
            $GLOBALS['inheritedDatabaseConnection'] = DB::connection()->getPdo();
            DB::connection()->setPdo(null)->setReadPdo(null);

            try {
                DB::reconnect();
                $limiter = new RateLimiter(Cache::store('database'));

                foreach (range(1, $rounds) as $round) {
                    usleep((int) max(0, ($startsAt + $round * $secondsBetweenRounds - microtime(true)) * 1_000_000));
                    $limiter->tooManyAttempts("client-{$round}", 100);
                    $limiter->hit("client-{$round}");
                }

                file_put_contents($outcomeFile, "counted\n", FILE_APPEND | LOCK_EX);
            } catch (Throwable $exception) {
                file_put_contents($outcomeFile, 'error: '.$exception->getMessage()."\n", FILE_APPEND | LOCK_EX);
            } finally {
                // Skip shutdown and destructors, which would touch the parent's socket.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $processIds[] = $processId;
    }

    foreach ($processIds as $processId) {
        pcntl_waitpid($processId, $status);
    }

    $outcomes = file($outcomeFile, FILE_IGNORE_NEW_LINES);
    unlink($outcomeFile);

    expect($outcomes)->toBe(array_fill(0, $processes, 'counted'));
});
