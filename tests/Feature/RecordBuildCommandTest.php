<?php

declare(strict_types=1);

use App\Services\AppBuildService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

it('skips recording when the tree is not a git repository', function (): void {
    $buildFile = app(AppBuildService::class)->buildFile();
    File::put($buildFile, json_encode(['commit' => str_repeat('a', 40)]));

    Process::fake([
        'git rev-parse --show-toplevel HEAD' => Process::result(
            output: '',
            errorOutput: 'fatal: not a git repository (or any of the parent directories): .git',
            exitCode: 128,
        ),
    ]);

    $this->artisan('instituta:record-build')->assertSuccessful();

    expect(is_file($buildFile))->toBeFalse();
});

it('warns and keeps success when git reports another checkout', function (): void {
    $buildFile = app(AppBuildService::class)->buildFile();
    File::delete($buildFile);

    Process::fake([
        'git rev-parse --show-toplevel HEAD' => Process::result(
            output: "/tmp/other-checkout\n".str_repeat('b', 40)."\n",
        ),
    ]);

    $this->artisan('instituta:record-build')
        ->expectsOutputToContain('No build ID recorded')
        ->assertSuccessful();

    expect(is_file($buildFile))->toBeFalse();
});
