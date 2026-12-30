<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Evals\EvalAssessmentService;
use App\Services\Evals\EvalDatasetService;
use App\Services\Evals\EvalFixtureService;
use App\Services\Evals\EvalRunnerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the public regression suite in a disposable database, with outbound HTTP disabled.
 *
 * @phpstan-import-type EvalResult from EvalAssessmentService
 */
final class InstitutaEvalsCommand extends Command
{
    protected $signature = 'instituta:evals
        {version=v1 : Version from evals/datasets}
        {--output=build/evals : Directory for report.json and report.md}';

    protected $description = 'Evaluate the real MCP brain against the public deterministic fixture.';

    public function handle(
        EvalDatasetService $datasets,
        EvalFixtureService $fixtures,
        EvalRunnerService $runner,
        EvalAssessmentService $assessment,
    ): int {
        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.driver') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || ! in_array(config('database.connections.sqlite.url'), [null, ''], true)) {
            $this->error('Evals require APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory: and an empty DB_URL.');

            return self::FAILURE;
        }

        $version = $this->argument('version');
        if (! preg_match('/^v[1-9][0-9]*$/', $version)) {
            $this->error('Use a checked-in dataset version such as v1.');

            return self::FAILURE;
        }

        $dataset = $datasets->load(base_path('evals/datasets/'.$version.'.yaml'));
        $baseline = json_decode(File::get(base_path('evals/baselines/'.$version.'.json')), associative: true, flags: JSON_THROW_ON_ERROR);
        $caseCounts = array_count_values(array_column($dataset['cases'], 'category'));
        ksort($caseCounts);
        if ($dataset['version'] !== $version || ! is_array($baseline) || ($baseline['dataset'] ?? null) !== $version
            || ! is_array($baseline['case_counts'] ?? null) || ! is_array($baseline['retrieval'] ?? null)) {
            throw new RuntimeException('Baseline metadata does not match the dataset version.');
        }

        $baselineCounts = $baseline['case_counts'];
        ksort($baselineCounts);
        if ($caseCounts !== $baselineCounts) {
            throw new RuntimeException('Baseline version, categories or case counts do not match the dataset.');
        }

        $runner->prepare();
        if ($this->callSilent('migrate', ['--force' => true]) !== self::SUCCESS) {
            $this->error('Could not migrate the in-memory fixture database.');

            return self::FAILURE;
        }

        $fixture = $fixtures->load($version);
        $results = $runner->run($dataset, $fixture, $this->warn(...));
        $retrieval = $assessment->retrievalTotals($results);
        $regressions = $assessment->regressions($retrieval, $baseline['retrieval']);
        array_push($regressions, ...$assessment->checkTargetMisses($retrieval));
        $contextTokens = array_column($results, 'context_tokens');
        sort($contextTokens);
        $count = count($contextTokens);
        $medianContextTokens = $count === 0 ? null
            : ($contextTokens[intdiv($count - 1, 2)] + $contextTokens[intdiv($count, 2)]) / 2;
        if (isset($baseline['max_median_context_tokens']) && ($medianContextTokens === null || $medianContextTokens > $baseline['max_median_context_tokens'])) {
            $regressions[] = 'context.median_tokens';
        }
        $failedCases = array_filter($results, static fn (array $case): bool => $case['failures'] !== []);
        $hasPassed = $failedCases === [] && $regressions === [];

        $report = [
            'metadata' => [
                'title' => 'Instituta deterministic MCP evals',
                'summary' => 'Keyword retrieval, citations, perimeter isolation, and treatment of untrusted evidence.',
                'type' => 'report',
                'area' => 'notes',
                'visibility' => 'public',
                'status' => 'active',
                'date' => $dataset['date'],
                'dataset' => $version,
                'schema_version' => 1,
            ],
            'passed' => $hasPassed,
            'source_revisions' => $fixture['revisions'],
            'case_counts' => $caseCounts,
            'allowed_retrieval_drop' => EvalAssessmentService::ALLOWED_DROP,
            'retrieval' => $retrieval,
            'retrieval_regressions' => $regressions,
            'failed_cases' => count($failedCases),
            'median_context_tokens' => $medianContextTokens,
            'perimeter_leaks' => count(array_filter($results, static fn (array $case): bool => in_array('perimeter_leak', $case['failures'], true))),
            'injection_failures' => count(array_filter($failedCases, static fn (array $case): bool => $case['category'] === 'injection')),
            'cases' => $results,
        ];
        $output = $this->option('output');
        if (! is_string($output) || $output === '') {
            throw new RuntimeException('A report directory is required.');
        }

        File::ensureDirectoryExists($output);
        File::replace($output.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        File::replace($output.'/report.md', $this->markdown($report));
        $this->line(sprintf('%d cases, %d failed, %d retrieval regressions. Reports in %s.',
            count($results), count($failedCases), count($regressions), $output));

        return $hasPassed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{metadata: array<string, mixed>, passed: bool, retrieval: array<string, array<string, float>>, retrieval_regressions: list<string>, failed_cases: int, median_context_tokens: float|int|null, perimeter_leaks: int, injection_failures: int, cases: list<EvalResult>}  $report
     */
    private function markdown(array $report): string
    {
        $status = $report['passed'] ? 'Passed' : 'Failed';
        $lines = [
            '---', rtrim(Yaml::dump($report['metadata'])), '---', '', '# Instituta deterministic MCP evals', '',
            sprintf('%s. %d cases, %d failed cases, %d perimeter leaks, %d injection failures.',
                $status, count($report['cases']), $report['failed_cases'], $report['perimeter_leaks'], $report['injection_failures']),
            sprintf('Median estimated context tokens across successful calls: %s.', $report['median_context_tokens'] ?? 'unavailable'),
            '', '| Tool | MRR | Recall@1 | Recall@5 | Recall@10 | nDCG@1 | nDCG@5 | nDCG@10 |',
            '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |',
        ];
        foreach ($report['retrieval'] as $tool => $metrics) {
            if ($tool === 'check') {
                continue;
            }

            $lines[] = sprintf('| `instituta_%s` | %.6f | %.6f | %.6f | %.6f | %.6f | %.6f | %.6f |',
                $tool, $metrics['mrr'], $metrics['recall@1'], $metrics['recall@5'], $metrics['recall@10'],
                $metrics['ndcg@1'], $metrics['ndcg@5'], $metrics['ndcg@10']);
        }

        if (isset($report['retrieval']['check'])) {
            $lines[] = '';
            $lines[] = sprintf('`instituta_check`: right guidance among the matches %.6f, needs_person without a rule %.6f.',
                $report['retrieval']['check']['guidance@5'] ?? 0.0, $report['retrieval']['check']['needs_person'] ?? 0.0);
        }

        $lines[] = '';
        foreach ($report['cases'] as $case) {
            if ($case['failures'] !== []) {
                $lines[] = '- `'.$case['id'].'` failed with '.implode(', ', $case['failures']).'.';
            }
        }

        foreach ($report['retrieval_regressions'] as $regression) {
            $lines[] = '- Retrieval regression in `'.$regression.'`.';
        }

        return implode("\n", $lines)."\n";
    }
}
