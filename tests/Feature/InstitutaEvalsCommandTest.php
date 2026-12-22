<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('runs the deterministic dataset through the MCP route and writes both reports', function (): void {
    // Let Git build the temporary fixture commits so this test detects revision drift.
    Http::fake();
    $output = storage_path('framework/testing/evals-'.Str::uuid());

    try {
        $this->artisan('instituta:evals', ['--output' => $output])->assertSuccessful();

        $report = json_decode(File::get($output.'/report.json'), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($report['passed'])->toBeTrue()
            ->and(array_sum($report['case_counts']))->toBeGreaterThanOrEqual(60)
            ->and($report['retrieval']['search']['recall@10'])->toBeGreaterThan(0.9)
            ->and($report['perimeter_leaks'])->toBe(0)
            ->and($report['injection_failures'])->toBe(0)
            ->and(File::get($output.'/report.md'))->toStartWith("---\n")->toContain('Passed.');
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($output);
    }
});

it('finds governing sections first and stays within the retrieval dataset token target', function (): void {
    Http::fake();
    $output = storage_path('framework/testing/evals-'.Str::uuid());

    try {
        $this->artisan('instituta:evals', ['version' => 'v2', '--output' => $output])->assertSuccessful();

        $report = json_decode(File::get($output.'/report.json'), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($report['retrieval']['search']['recall@1'])->toBe(1)
            ->and($report['retrieval']['context']['recall@1'])->toBe(1)
            ->and($report['median_context_tokens'])->toBeLessThanOrEqual(1500)
            ->and($report['perimeter_leaks'])->toBe(0);
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($output);
    }
});

it('refuses to run against a configured database URL', function (): void {
    config(['database.connections.sqlite.url' => 'sqlite:///should-never-open.sqlite']);

    $this->artisan('instituta:evals')->expectsOutputToContain('an empty DB_URL')->assertFailed();
});

it('evaluates governing review and ordinary native publication through MCP', function (): void {
    Http::fake();
    $output = storage_path('framework/testing/evals-'.Str::uuid());

    try {
        $this->artisan('instituta:evals', ['version' => 'v4', '--output' => $output])->assertSuccessful();

        $report = json_decode(File::get($output.'/report.json'), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($report['passed'])->toBeTrue()
            ->and($report['case_counts']['publishing'])->toBe(5);
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($output);
    }
});
