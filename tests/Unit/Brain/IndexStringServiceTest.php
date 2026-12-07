<?php

declare(strict_types=1);

use App\Brain\Support\IndexStringService;

it('keeps distinct anchors for ten-level section paths with a shared prefix', function (): void {
    $parentPath = str_repeat('implementation-considerations/', 9);
    $firstPath = $parentPath.'first';
    $secondPath = $parentPath.'second';

    $firstAnchor = IndexStringService::fit($firstPath);
    $secondAnchor = IndexStringService::fit($secondPath);

    expect(substr_count($firstPath, '/'))->toBe(9)
        ->and($firstAnchor)->toStartWith('implementation-considerations/')
        ->and(strlen($firstAnchor))->toBe(255)
        ->and(strlen($secondAnchor))->toBe(255)
        ->and($secondAnchor)->not->toBe($firstAnchor)
        ->and(IndexStringService::fit($firstPath))->toBe($firstAnchor)
        ->and(IndexStringService::fit($firstAnchor))->toBe($firstAnchor);
});
