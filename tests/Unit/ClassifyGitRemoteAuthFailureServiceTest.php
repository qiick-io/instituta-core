<?php

declare(strict_types=1);

use App\Enums\GitRemoteAuthFailureEnum;
use App\Services\ClassifyGitRemoteAuthFailureService;

it('classifies authentication and visibility failures without echoing secrets', function (string $stderr, GitRemoteAuthFailureEnum $expected): void {
    $failure = app(ClassifyGitRemoteAuthFailureService::class)->fromProcessOutput($stderr);

    expect($failure)->toBe($expected)
        ->and($failure?->safeMessage())->not->toContain('ghs_')
        ->and($failure?->safeMessage())->not->toContain('secret');
})->with([
    ['Authentication failed for https://github.com/acme/brain', GitRemoteAuthFailureEnum::AuthFailed],
    ['remote: Write access to repository not granted.', GitRemoteAuthFailureEnum::WrongScope],
    ['fatal: repository not found', GitRemoteAuthFailureEnum::NotVisible],
    ['HTTP 404', GitRemoteAuthFailureEnum::NotVisible],
    ['token was revoked', GitRemoteAuthFailureEnum::Expired],
    ['Could not resolve host: github.com', GitRemoteAuthFailureEnum::Unreachable],
]);
