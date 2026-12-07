<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\GitRemoteAuthFailureEnum;

/**
 * Maps Git stderr to a safe failure enum. Never returns raw remote output (#496).
 */
final class ClassifyGitRemoteAuthFailureService
{
    /** Match Git's access-denial diagnostics without treating other transport errors as auth failures. */
    public function fromAnonymousGithubOutput(string $errorOutput): ?GitRemoteAuthFailureEnum
    {
        return preg_match('/could not read username for |authentication failed|repository not found|rate limit exceeded|(?:returned error: |^http )(?:401|403|404|429)\b/im', $errorOutput) === 1
            ? GitRemoteAuthFailureEnum::AnonymousAccessRefused
            : null;
    }

    public function fromProcessOutput(string $errorOutput, string $standardOutput = ''): ?GitRemoteAuthFailureEnum
    {
        $haystack = strtolower($errorOutput."\n".$standardOutput);

        if ($haystack === "\n" || trim($haystack) === '') {
            return null;
        }

        if (str_contains($haystack, 'expired') || str_contains($haystack, 'token was revoked')) {
            return GitRemoteAuthFailureEnum::Expired;
        }

        if (
            str_contains($haystack, 'insufficient_scope')
            || (str_contains($haystack, 'must have') && str_contains($haystack, 'permission'))
            || str_contains($haystack, 'write access to repository')
            || str_contains($haystack, 'not allowed to access')
        ) {
            return GitRemoteAuthFailureEnum::WrongScope;
        }

        if (
            str_contains($haystack, 'authentication failed')
            || str_contains($haystack, 'invalid username or password')
            || str_contains($haystack, 'terminal prompts disabled')
            || str_contains($haystack, 'access denied')
            || str_contains($haystack, '401')
            || str_contains($haystack, 'http basic:')
        ) {
            return GitRemoteAuthFailureEnum::AuthFailed;
        }

        if (
            str_contains($haystack, '403')
            || str_contains($haystack, 'permission denied')
            || str_contains($haystack, 'repository access blocked')
        ) {
            return GitRemoteAuthFailureEnum::WrongScope;
        }

        if (
            str_contains($haystack, '404')
            || str_contains($haystack, 'not found')
            || str_contains($haystack, 'does not exist')
            || str_contains($haystack, 'repository not found')
        ) {
            return GitRemoteAuthFailureEnum::NotVisible;
        }

        if (
            str_contains($haystack, 'could not resolve host')
            || str_contains($haystack, 'failed to connect')
            || str_contains($haystack, 'connection timed out')
            || str_contains($haystack, 'unable to access')
        ) {
            return GitRemoteAuthFailureEnum::Unreachable;
        }

        return null;
    }
}
