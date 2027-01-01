<?php

declare(strict_types=1);

use App\Brain\Support\TokenEstimator;

$mode = $argv[1] ?? null;
if (count($argv) !== 2 || ! in_array($mode, ['inputs', 'score'], true)) {
    fwrite(STDERR, "Usage: php evals/lesson-index-selection.php inputs|score\n");
    exit(2);
}

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

if (is_file($root.'/bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE') !== false) {
    throw new RuntimeException('Run this eval in a checkout without cached Laravel configuration.');
}

$path = tempnam(sys_get_temp_dir(), 'instituta-lesson-index-');
if ($path === false) {
    throw new RuntimeException('Unable to create the recall capture file.');
}

register_shutdown_function(static fn () => unlink($path));
putenv('INSTITUTA_LESSON_INDEX_EVAL_OUTPUT='.$path);
putenv('INSTITUTA_LESSON_INDEX_EVAL_MODE='.$mode);
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
putenv('DB_URL=');

$process = proc_open([
    PHP_BINARY, 'artisan', 'test', 'tests/Feature/AgentLessonBroadCredentialTest.php', 'tests/Feature/AgentLessonCaptureTest.php',
    '--filter=evaluates coding recall|measures lesson recall precision',
], [STDIN, STDERR, STDERR], $pipes, $root);
if (! is_resource($process) || proc_close($process) !== 0) {
    exit(1);
}

$encode = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$datasets = [];
foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $entry) {
    $row = json_decode($entry, true, flags: JSON_THROW_ON_ERROR);
    $datasets[$row['dataset']][] = $row;
}

ksort($datasets);
$fixtureDirectory = __DIR__.'/fixtures/lesson-index-selection';
$prompt = file_get_contents($fixtureDirectory.'/prompt.txt');
if ($prompt === false || count($datasets) !== 9) {
    throw new RuntimeException('Expected the fixed prompt, the eight original datasets and the non-coding extension.');
}

$inputs = array_map(static fn (array $rows): array => array_column($rows, 'input'), $datasets);
$digest = static fn (array $rows): string => hash('sha256', $encode([$prompt, $rows]));

if ($mode === 'inputs') {
    // The exported bundles contain neither case labels nor answers from any retrieval arm.
    fwrite(STDOUT, $encode([
        'prompt' => $prompt,
        'bundles' => array_values(array_map(static fn (array $rows): array => ['sha256' => $digest($rows), 'queries' => $rows], $inputs)),
    ]).PHP_EOL);
    exit(0);
}

$predictions = json_decode((string) file_get_contents($fixtureDirectory.'/selections.json'), true, flags: JSON_THROW_ON_ERROR);
if (array_keys($predictions) !== array_keys($datasets)) {
    throw new RuntimeException('Predictions must cover each dataset in order.');
}

foreach ($datasets as $dataset => $rows) {
    $prediction = $predictions[$dataset];
    if ($prediction['sha256'] !== $digest($inputs[$dataset]) || count($prediction['selections']) !== count($rows)) {
        throw new RuntimeException('The predictions do not match the fixed inputs for '.$dataset);
    }

    $metrics = [];
    $indexTokens = [];
    $candidateCounts = [];
    $prefilterLoss = 0;
    $primingDeliveries = 0;
    foreach ($rows as $position => $row) {
        $input = $row['input'];
        $selection = $prediction['selections'][$position];
        $outputs = ['lexical' => $row['lexical'], 'I' => $selection['I'],
            'L+I' => $input['index'] === $input['prefiltered'] ? $selection['I'] : $selection['L+I']];
        $allowed = ['I' => $input['index'], 'L+I' => $input['prefiltered']];
        $expected = $row['expected'];
        $primingDeliveries += $row['primed'];
        $prefilterLoss += count(array_diff($expected, array_keys($input['prefiltered']))) - count(array_diff($expected, array_keys($input['index'])));

        foreach ($allowed as $variant => $index) {
            $chosen = $outputs[$variant];
            if (count($chosen) > 3 || count($chosen) !== count(array_unique($chosen)) || array_diff($chosen, array_keys($index)) !== []) {
                throw new RuntimeException("Invalid {$variant} selection for {$dataset} query ".($position + 1));
            }

            // Estimate the compact production form with synthetic UUIDs of the same wire length.
            $lines = [];
            foreach ($index as $id => $text) {
                $lines[] = sprintf('00000000-0000-4000-8000-%012d', (int) substr($id, 1)).' | '.$text;
            }
            $indexTokens[$variant][] = TokenEstimator::forText($encode(['lesson_index' => $lines]));
            $candidateCounts[$variant][] = count($lines);
        }

        foreach ($outputs as $variant => $delivered) {
            $metrics[$variant] ??= ['recalled' => 0, 'expected_deliveries' => 0, 'extras' => 0, 'false_controls' => 0, 'controls' => 0, 'misses_by_position' => [], 'extras_by_position' => []];
            $misses = array_values(array_diff($expected, $delivered));
            $extras = array_values(array_diff($delivered, $expected));
            $metrics[$variant]['recalled'] += count($expected) - count($misses);
            $metrics[$variant]['expected_deliveries'] += count($expected);
            $metrics[$variant]['extras'] += count($extras);
            $metrics[$variant]['false_controls'] += (int) ($expected === [] && $delivered !== []);
            $metrics[$variant]['controls'] += (int) ($expected === []);

            if ($misses !== []) {
                $metrics[$variant]['misses_by_position'][$position + 1] = $misses;
            }

            if ($extras !== []) {
                $metrics[$variant]['extras_by_position'][$position + 1] = $extras;
            }
        }
    }

    fwrite(STDOUT, $encode([
        'dataset' => $dataset, 'cases' => count($rows), 'metrics' => $metrics, 'index_tokens_by_call' => $indexTokens,
        'candidates_by_call' => $candidateCounts, 'prefilter_loss' => $prefilterLoss, 'priming_deliveries' => $primingDeliveries,
    ]).PHP_EOL);
}
