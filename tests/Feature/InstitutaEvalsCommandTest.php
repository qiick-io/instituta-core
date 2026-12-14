<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

it('runs the deterministic dataset through the MCP route and writes both reports', function (): void {
    $revisions = [
        'asterglen-kite' => '968bec1b50d8fc5e3abccac2a9195a7d20556981',
        'asterglen-reference' => 'a7ebb0ac1256eefcfc6c9450344130e2949d8cec',
        'asterglen-sundial' => 'ebf31595e703618dd7f51f331872f184b94b4f48',
        'wickerwake-lantern' => '50cadf7ab6df0f297e891f56e9c50f48e0b45e23',
    ];
    Process::fake(function (PendingProcess $process) use ($revisions) {
        expect($process->command[0])->toBe('git');

        return match ($process->command[1]) {
            'init' => tap(Process::result(), fn () => File::makeDirectory($process->path.'/.git')),
            'rev-parse' => Process::result($revisions[basename($process->path)]),
            '-c', 'commit' => Process::result(),
            default => throw new RuntimeException('Unexpected fixture Git command.'),
        };
    });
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

it('refuses to run against a configured database URL', function (): void {
    config(['database.connections.sqlite.url' => 'sqlite:///should-never-open.sqlite']);

    $this->artisan('instituta:evals')->expectsOutputToContain('an empty DB_URL')->assertFailed();
});
