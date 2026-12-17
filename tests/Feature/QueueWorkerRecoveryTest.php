<?php

declare(strict_types=1);

use App\Console\ResilientQueueWorkCommand;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\DB;

it('keeps the database worker polling through a failed restart lookup and still honors a new restart', function (): void {
    $this->freezeTime();
    $start = now()->getTimestamp();
    $unavailable = new PDOException('Max connect timeout reached');
    $unavailable->errorInfo = ['HY000', 9001, 'Max connect timeout reached'];
    $missingTable = new PDOException('Cache table is missing');
    $missingTable->errorInfo = ['42S02', 1146, 'Cache table is missing'];
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')
        ->once()->andThrow($unavailable)->ordered();
    $store->shouldReceive('get')->with('illuminate:queue:restart')
        ->once()->andReturn($start - 20)->ordered();
    $store->shouldReceive('get')->with('illuminate:queue:restart')
        ->once()->andThrow($unavailable)->ordered();
    $store->shouldReceive('get')->with('illuminate:queue:restart')
        ->once()->andReturn($start + 1)->ordered();
    $store->shouldReceive('get')->with('illuminate:queue:restart')
        ->once()->andThrow($missingTable)->ordered();

    $originalCache = new Repository($store);
    $this->app->instance('cache.store', $originalCache);
    $worker = Mockery::mock(Worker::class);
    $this->app->instance('queue.worker', $worker);
    $worker->shouldReceive('setName')->once()->andReturnSelf();

    $restartCache = null;
    $worker->shouldReceive('setCache')->twice()->withArgs(function (Repository $cache) use (&$restartCache): bool {
        $restartCache = $cache;

        return true;
    })->andReturnSelf();
    $worker->shouldReceive('daemon')->once()->withArgs(fn (string $connection): bool => $connection === 'database')
        ->andReturnUsing(function () use ($start, &$restartCache): int {
            expect(Worker::$stopOnLostConnection)->toBeFalse()
                ->and($restartCache->get('illuminate:queue:restart'))->toBe($start - 1)
                ->and($restartCache->get('illuminate:queue:restart'))->toBe($start - 1)
                ->and($restartCache->get('illuminate:queue:restart'))->toBe($start - 1)
                ->and($restartCache->get('illuminate:queue:restart'))->toBe($start + 1);
            expect(fn () => $restartCache->get('illuminate:queue:restart'))->toThrow(PDOException::class, 'Cache table is missing');

            return Worker::EXIT_SUCCESS;
        });

    expect($this->app->make(WorkCommand::class))->toBeInstanceOf(ResilientQueueWorkCommand::class);
    $this->artisan('queue:work', ['connection' => 'database'])->assertSuccessful();
    expect($restartCache)->toBe($originalCache)
        ->and(Worker::$stopOnLostConnection)->toBeTrue();
});
