<?php

declare(strict_types=1);

use App\Services\SourceWritePressureService;
use Illuminate\Support\Facades\DB;

it('defers MySQL maintenance for running queries or dirty pages', function (int $threads, int $dirty, int $total, bool $isBusy): void {
    DB::shouldReceive('getDriverName')->once()->andReturn('mysql');
    DB::shouldReceive('selectFromWriteConnection')->once()->andReturn([
        (object) ['Variable_name' => 'Threads_running', 'Value' => (string) $threads],
        (object) ['Variable_name' => 'Innodb_buffer_pool_pages_dirty', 'Value' => (string) $dirty],
        (object) ['Variable_name' => 'Innodb_buffer_pool_pages_total', 'Value' => (string) $total],
    ]);

    expect(app(SourceWritePressureService::class)->isUnderPressure())->toBe($isBusy);
})->with([
    'available' => [7, 49, 100, false],
    'running threads' => [8, 0, 100, true],
    'dirty buffer pool' => [1, 50, 100, true],
    'missing buffer metrics' => [1, 0, 0, false],
]);
