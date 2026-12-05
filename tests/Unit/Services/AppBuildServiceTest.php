<?php

declare(strict_types=1);

use App\Services\AppBuildService;

it('shortens a commit sha and links the product repository', function (): void {
    config(['app.build' => 'abcdef1234567890abcdef1234567890abcdef12']);

    expect(app(AppBuildService::class)->current())->toBe([
        'id' => 'abcdef1',
        'url' => 'https://github.com/qiick-io/instituta-core/commit/abcdef1234567890abcdef1234567890abcdef12',
    ]);
});

it('shows a free-form build label without a URL', function (): void {
    config(['app.build' => 'cloud-build-42']);

    expect(app(AppBuildService::class)->current())->toBe([
        'id' => 'cloud-build-42',
        'url' => null,
    ]);
});

it('returns null when no build is configured or recorded', function (): void {
    config(['app.build' => null]);
    $buildFile = app(AppBuildService::class)->buildFile();

    if (is_file($buildFile)) {
        unlink($buildFile);
    }

    expect(app(AppBuildService::class)->current())->toBeNull();
});

it('reads the commit recorded in bootstrap/cache/build.json', function (): void {
    config(['app.build' => '']);
    $buildFile = app(AppBuildService::class)->buildFile();
    file_put_contents($buildFile, json_encode([
        'commit' => 'fedcba9876543210fedcba9876543210fedcba98',
        'built_at' => '2026-12-05T18:00:00Z',
    ]));

    expect(app(AppBuildService::class)->current())->toBe([
        'id' => 'fedcba9',
        'url' => 'https://github.com/qiick-io/instituta-core/commit/fedcba9876543210fedcba9876543210fedcba98',
    ]);
});

it('ignores a recorded stamp without a commit string', function (): void {
    config(['app.build' => null]);
    $buildFile = app(AppBuildService::class)->buildFile();
    file_put_contents($buildFile, json_encode(['built_at' => '2026-12-05T18:00:00Z']));

    expect(app(AppBuildService::class)->current())->toBeNull();
});
