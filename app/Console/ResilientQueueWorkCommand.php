<?php

declare(strict_types=1);

namespace App\Console;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\MySqlConnection;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Keeps Laravel's daemon polling through a MySQL outage without replaying a reserved job. */
final class ResilientQueueWorkCommand extends WorkCommand
{
    protected function downForMaintenance(): bool
    {
        // The daemon performs its own guarded check, including at startup.
        return (bool) $this->option('once') && parent::downForMaintenance();
    }

    protected function runWorker($connection, $queue): ?int
    {
        // Pause polling costs two cache reads per loop on the database store, for a signal Instituta never sends.
        // Stop the workers to contain a runaway job (docs/runbooks/incident.md).
        Worker::$pausable = false;

        if ($this->option('once')) {
            return parent::runWorker($connection, $queue);
        }

        $hasMysqlCache = $this->isMysqlStore($this->cache->getStore());
        $hasMysqlQueue = config("queue.connections.$connection.driver") === 'database'
            && DB::connection(config("queue.connections.$connection.connection")) instanceof MySqlConnection;
        $hasMysqlMaintenance = config('app.maintenance.driver') === 'cache'
            && $this->isMysqlStore(Cache::store(config('app.maintenance.store') ?: null)->getStore());

        if (! $hasMysqlCache && ! $hasMysqlQueue && ! $hasMysqlMaintenance) {
            return parent::runWorker($connection, $queue);
        }

        $worker = $this->worker;
        $this->worker = new ResilientQueueWorkerService($worker);

        try {
            return parent::runWorker($connection, $queue);
        } finally {
            $this->worker = $worker;
        }
    }

    private function isMysqlStore(mixed $store): bool
    {
        return $store instanceof DatabaseStore && $store->getConnection() instanceof MySqlConnection;
    }
}
