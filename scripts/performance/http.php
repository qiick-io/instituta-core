<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

// This router is only for a PHP server bound to the fixture's loopback port.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || getenv('APP_ENV') !== 'testing') {
    http_response_code(404);

    return;
}

define('LARAVEL_START', microtime(true));
require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/database.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$queryCount = 0;
$keywordRankingCount = 0;
$app->afterBootstrapping(RegisterProviders::class, static function () use (&$queryCount, &$keywordRankingCount): void {
    performanceDatabase();
    // The authorization memo expires with each second, so a request that crosses one repeats a few lookups.
    // The smoke check compares counts and stops the clock. The full run keeps it for its database cache locks.
    if (config('cache.default') === 'array') {
        Date::setTestNow(Date::now());
    }
    DB::listen(static function (QueryExecuted $query) use (&$queryCount, &$keywordRankingCount): void {
        $queryCount++;
        // The compatibility path ranks in SQL, while the indexed path loads shortlisted bodies for PHP ranking.
        $keywordRankingCount += (int) (str_contains($query->sql, 'as `keyword_scores`')
            || str_contains($query->sql, 'END AS short_body'));
    });
});

$request = Request::capture();
$kernel = $app->make(Kernel::class);

if ($request->getPathInfo() === '/__instituta_performance') {
    $kernel->bootstrap();
    $database = performanceDatabase();
    $isReady = $database->table('organisations')->where('slug', 'perf-harbor-0')->exists();
    header('Content-Type: application/json');
    http_response_code($isReady ? 200 : 503);
    echo json_encode(['database' => $database->getDatabaseName(), 'ready' => $isReady], JSON_THROW_ON_ERROR);

    return;
}

$response = $kernel->handle($request);
$response->headers->set('X-Performance-Queries', (string) $queryCount);
$response->headers->set('X-Performance-Keyword-Rankings', (string) $keywordRankingCount);
$response->headers->set('X-Performance-Peak-Bytes', (string) memory_get_peak_usage());
$response->send();
$kernel->terminate($request, $response);
