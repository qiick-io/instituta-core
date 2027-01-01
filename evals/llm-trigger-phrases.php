<?php

declare(strict_types=1);

$variants = ['lexical', 'a', 'b', 'a+b'];
$variant = $argv[1] ?? null;
if (count($argv) > 2 || ($variant !== null && ! in_array($variant, $variants, true))) {
    fwrite(STDERR, "Usage: php evals/llm-trigger-phrases.php [lexical|a|b|a+b]\n");
    exit(2);
}

$root = dirname(__DIR__);
if (is_file($root.'/bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE') !== false) {
    throw new RuntimeException('Run the comparison in a checkout without cached Laravel configuration.');
}

$report = tempnam(sys_get_temp_dir(), 'instituta-trigger-phrases-');
if ($report === false) {
    throw new RuntimeException('Unable to create the recall metrics file.');
}

register_shutdown_function(static fn () => unlink($report));
putenv('INSTITUTA_LESSON_EVAL_REPORT='.$report);
putenv('INSTITUTA_LESSON_EVAL_FLOOR');
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
putenv('DB_URL=');

foreach ($variant === null ? $variants : [$variant] as $measurementVariant) {
    file_put_contents($report, '');
    putenv('INSTITUTA_LESSON_TRIGGER_VARIANT='.$measurementVariant);

    $process = proc_open([
        PHP_BINARY, 'artisan', 'test', 'tests/Feature/AgentLessonBroadCredentialTest.php', 'tests/Feature/AgentLessonCaptureTest.php',
        '--filter=evaluates coding recall|measures lesson recall precision',
    ], [STDIN, STDERR, STDERR], $pipes, $root);
    if (! is_resource($process) || proc_close($process) !== 0) {
        exit(1);
    }

    $metrics = file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($metrics === false || count($metrics) !== 8) {
        throw new RuntimeException('Expected metrics from seven benchmark datasets and the holdout.');
    }

    foreach ($metrics as $entry) {
        $measurement = json_decode($entry, true, flags: JSON_THROW_ON_ERROR);
        fwrite(STDOUT, json_encode(['variant' => $measurementVariant, ...$measurement], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
