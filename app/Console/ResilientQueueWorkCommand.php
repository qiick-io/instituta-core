<?php

declare(strict_types=1);

namespace App\Console;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\MySqlConnection;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Keeps Laravel's daemon polling through a MySQL outage without replaying a reserved job. */
final class ResilientQueueWorkCommand extends WorkCommand
{
    /** MySQL client connection loss and the proxy's upstream connect timeout. */
    private const array LOST_CONNECTION_ERRORS = [2002, 2003, 2006, 2013, 2055, 9001];

    protected function runWorker($connection, $queue): ?int
    {
        if ($this->option('once')) {
            return parent::runWorker($connection, $queue);
        }

        $cache = $this->cache;
        $store = $cache->getStore();
        $hasMysqlCache = $store instanceof DatabaseStore && $store->getConnection() instanceof MySqlConnection;
        $hasMysqlQueue = config("queue.connections.$connection.driver") === 'database'
            && DB::connection(config("queue.connections.$connection.connection")) instanceof MySqlConnection;

        if (! $hasMysqlCache && ! $hasMysqlQueue) {
            return parent::runWorker($connection, $queue);
        }

        if ($hasMysqlCache) {
            $this->cache = new class($store, now()->getTimestamp() - 1, self::LOST_CONNECTION_ERRORS) extends Repository
            {
                private const string RESTART_KEY = 'illuminate:queue:restart';

                /** @param list<int> $lostConnectionErrors */
                public function __construct(DatabaseStore $store, private int $restartTimestamp, private readonly array $lostConnectionErrors)
                {
                    parent::__construct($store);
                }

                /** @param \UnitEnum|array<array-key, string>|string $key */
                public function get($key, $default = null): mixed
                {
                    if ($key !== self::RESTART_KEY) {
                        return parent::get($key, $default);
                    }

                    try {
                        // Ignore a restart from before this daemon even if its first cache read failed.
                        $this->restartTimestamp = max($this->restartTimestamp, (int) parent::get($key, $default));
                    } catch (PDOException $exception) {
                        if (! in_array((int) ($exception->errorInfo[1] ?? 0), $this->lostConnectionErrors, true)) {
                            throw $exception;
                        }
                    }

                    return $this->restartTimestamp;
                }
            };
        }

        // Laravel already catches failed queue polls and sleeps between them. Keep its
        // reservation, attempt and timeout handling so an interrupted job is never replayed here.
        $shouldStopOnLostConnection = Worker::$stopOnLostConnection;
        Worker::$stopOnLostConnection = false;

        try {
            return parent::runWorker($connection, $queue);
        } finally {
            $this->cache = $cache;
            $this->worker->setCache($cache);
            Worker::$stopOnLostConnection = $shouldStopOnLostConnection;
        }
    }
}
