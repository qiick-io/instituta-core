<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/database.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
$database = performanceDatabase();
$reportPath = $argv[1] ?? '';

if (! is_file($reportPath)) {
    throw new InvalidArgumentException('Usage: php scripts/performance/slow-queries.php <load-report.json>');
}

$report = json_decode((string) file_get_contents($reportPath), true, flags: JSON_THROW_ON_ERROR);
$startedAt = new DateTimeImmutable($report['startedAt']);
$finishedAt = new DateTimeImmutable($report['finishedAt']);
$database->statement("SET SESSION time_zone = '+00:00'");
$database->statement('SET SESSION information_schema_stats_expiry = 0');
$server = $database->selectOne('SELECT DATABASE() AS selected_database, VERSION() AS version,
    @@sql_require_primary_key AS requires_primary_key, @@GLOBAL.long_query_time AS long_query_time,
    @@GLOBAL.slow_query_log AS slow_query_log, @@GLOBAL.log_output AS log_output,
    @@GLOBAL.innodb_buffer_pool_size AS buffer_pool_bytes, @@GLOBAL.temptable_max_ram AS temptable_ram_bytes,
    @@GLOBAL.tmp_table_size AS tmp_table_bytes, @@GLOBAL.connection_memory_limit AS connection_memory_bytes,
    @@GLOBAL.global_connection_memory_limit AS all_connections_memory_bytes');

if ($server->selected_database !== $database->getDatabaseName() || (int) $server->slow_query_log !== 1
    || ! str_contains($server->log_output, 'TABLE') || (float) $server->long_query_time > 0.100) {
    throw new RuntimeException('Enable the slow log with log_output=TABLE and long_query_time <= 0.100 on the fixture server.');
}

$size = $database->selectOne('SELECT SUM(DATA_LENGTH) AS data_bytes, SUM(INDEX_LENGTH) AS index_bytes
    FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = ?', ['InnoDB']);
$plans = [];
$occurrences = [];

foreach ($database->cursor(<<<'SQL'
    SELECT start_time, TIME_TO_SEC(query_time) * 1000 + MICROSECOND(query_time) / 1000 AS query_ms,
           TIME_TO_SEC(lock_time) * 1000 + MICROSECOND(lock_time) / 1000 AS lock_ms,
           thread_id, rows_examined, rows_sent, sql_text
    FROM mysql.slow_log
    WHERE db = DATABASE() AND start_time >= ? AND start_time < ? AND query_time > CAST('00:00:00.100000' AS TIME(6))
    ORDER BY query_time DESC, start_time ASC
    SQL, [$startedAt->format('Y-m-d H:i:s.u'), $finishedAt->format('Y-m-d H:i:s.u')]) as $entry) {
    try {
        $digest = $database->selectOne('SELECT STATEMENT_DIGEST(?) AS digest', [$entry->sql_text])->digest;
    } catch (QueryException $exception) {
        // The slow log can contain control commands the digest parser cannot parse as SQL.
        if ((int) ($exception->errorInfo[1] ?? 0) !== 3677) {
            throw $exception;
        }

        $digest = null;
    }

    $digest ??= hash('sha256', $entry->sql_text);

    if (! isset($plans[$digest])) {
        $plan = ['sql' => $entry->sql_text];

        if (preg_match('/\A\s*(SELECT|WITH|INSERT|UPDATE|DELETE|REPLACE)\b/i', $entry->sql_text)) {
            try {
                $explained = $database->selectOne('EXPLAIN FORMAT=JSON '.$entry->sql_text);
                $plan['explain'] = json_decode((string) ($explained->{'EXPLAIN'} ?? ''), true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                $plan['explain_error'] = $exception->getMessage();
            }
        } else {
            $plan['explain_error'] = 'MySQL EXPLAIN does not support this statement type.';
        }

        $plans[$digest] = $plan;
    }

    $occurrences[] = [
        'digest' => $digest, 'started_at_utc' => $entry->start_time, 'query_ms' => (float) $entry->query_ms,
        'lock_ms' => (float) $entry->lock_ms, 'connection_id' => (int) $entry->thread_id,
        'rows_examined' => (int) $entry->rows_examined, 'rows_sent' => (int) $entry->rows_sent,
    ];
}

echo json_encode([
    'server' => $server,
    'size' => ['data_bytes' => (int) $size->data_bytes, 'index_bytes' => (int) $size->index_bytes],
    'plans' => (object) $plans,
    'occurrences' => $occurrences,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
