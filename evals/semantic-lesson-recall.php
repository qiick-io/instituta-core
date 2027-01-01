<?php

declare(strict_types=1);

// Run only the five labelled recall datasets against separate in-memory databases.
$baselineOnly = ($argv[1] ?? null) === '--baseline-only' && count($argv) === 2;
$floor = $argv[2] ?? null;
if (! $baselineOnly && (count($argv) !== 3 || $argv[1] !== '--floor' || ! is_numeric($floor) || (float) $floor <= 0.0 || (float) $floor > 1.0)) {
    fwrite(STDERR, "Usage: php evals/semantic-lesson-recall.php --floor <cosine in (0, 1]> | --baseline-only\n");
    exit(2);
}

$endpoint = getenv('OPENAI_COMPATIBLE_URL') ?: 'http://127.0.0.1:11434/v1';
$host = parse_url($endpoint, PHP_URL_HOST);
if (! $baselineOnly && ! in_array($host, ['127.0.0.1', '[::1]', 'localhost'], true) && ! getenv('OPENAI_COMPATIBLE_API_KEY')) {
    fwrite(STDOUT, "Skipped the remote embedding comparison. OPENAI_COMPATIBLE_API_KEY is absent from the process environment.\n");
    exit(0);
}

$report = tempnam(sys_get_temp_dir(), 'instituta-lesson-eval-');
if ($report === false) {
    throw new RuntimeException('Unable to create the recall metrics file.');
}

register_shutdown_function(static fn () => unlink($report));

foreach ($baselineOnly ? ['lexical_reference' => ''] : ['lexical_reference' => '', 'semantic_pilot' => $floor] as $variant => $cosine) {
    file_put_contents($report, '');
    putenv('INSTITUTA_LESSON_EVAL_REPORT='.$report);
    putenv('INSTITUTA_LESSON_EVAL_FLOOR='.$cosine);
    putenv('APP_ENV=testing');
    putenv('DB_CONNECTION=sqlite');
    putenv('DB_DATABASE=:memory:');
    putenv('DB_URL=');
    putenv('AI_EMBEDDINGS_ENABLED=false');
    putenv('AI_LESSON_RECALL_ENABLED=false');
    putenv('OPENAI_COMPATIBLE_URL='.$endpoint);

    $process = proc_open([
        PHP_BINARY, 'artisan', 'test', 'tests/Feature/AgentLessonBroadCredentialTest.php', 'tests/Feature/AgentLessonCaptureTest.php',
        '--filter=evaluates coding recall|measures lesson recall precision',
    ], [STDIN, STDOUT, STDERR], $pipes, dirname(__DIR__));
    if (! is_resource($process) || proc_close($process) !== 0) {
        exit(1);
    }

    $metrics = file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($metrics === false || count($metrics) !== 5) {
        throw new RuntimeException('Expected metrics from all five lesson datasets.');
    }

    foreach ($metrics as $entry) {
        $measurement = json_decode($entry, true, flags: JSON_THROW_ON_ERROR);
        fwrite(STDOUT, json_encode(['variant' => $variant, 'cosine_floor' => $cosine === '' ? null : (float) $cosine, ...$measurement], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
