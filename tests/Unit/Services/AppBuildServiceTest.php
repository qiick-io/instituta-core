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
