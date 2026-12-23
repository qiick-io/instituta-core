<?php

declare(strict_types=1);

use App\Services\Evals\EvalAssessmentService;
use App\Services\Evals\EvalDatasetService;
use App\Services\Evals\EvalFixtureService;
use App\Services\Evals\EvalRunnerService;
use App\Services\MysqlKeywordIndexService;
use Illuminate\Support\Facades\DB;

it('preserves MySQL keyword retrieval quality against the complete authorized ranker', function (string $version): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This eval compares both MySQL ranking paths.');
    }

    $runner = app(EvalRunnerService::class);
    $runner->prepare();
    $dataset = app(EvalDatasetService::class)->load(base_path("evals/datasets/{$version}.yaml"));
    // Both rankers must see the same corpus. The publishing eval runs in its own command test.
    $rankingCases = array_values(array_filter($dataset['cases'], static fn (array $case): bool => $case['category'] !== 'publishing'));
    assert($rankingCases !== []);
    $dataset['cases'] = $rankingCases;
    $fixture = app(EvalFixtureService::class)->load($version);
    $assessment = app(EvalAssessmentService::class);
    $index = app(MysqlKeywordIndexService::class);

    $index->invalidate();
    $reference = $runner->run($dataset, $fixture);
    $index->rebuild();
    expect($index->canSearchLive())->toBeTrue();
    $indexed = $runner->run($dataset, $fixture);
    $metrics = $assessment->retrievalTotals($indexed);
    $baseline = json_decode(file_get_contents(base_path("evals/baselines/{$version}.json")), true, flags: JSON_THROW_ON_ERROR);

    expect(array_filter(array_column($reference, 'failures', 'id')))->toBe([]);
    expect(array_filter(array_column($indexed, 'failures', 'id')))->toBe([]);
    expect($assessment->regressions($metrics, $assessment->retrievalTotals($reference)))->toBe([]);
    expect($assessment->regressions($metrics, $baseline['retrieval']))->toBe([]);
})->with(['v1', 'v2', 'v3', 'v4', 'v5', 'v6']);
