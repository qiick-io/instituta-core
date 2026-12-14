<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ResolvedGitAuthData;
use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Models\Source;
use RuntimeException;

/**
 * Resolves the source's linked organisation credential for Git operations.
 */
final class ResolveGitAuthService
{
    /**
     * @throws RuntimeException When a linked credential is unusable.
     */
    public function forSource(Source $source, string $remoteHost): ?ResolvedGitAuthData
    {
        $credential = $this->credentialForSource($source, $remoteHost);

        return $credential === null ? null : $this->fromCredential($credential);
    }

    /** Checks whether the link is usable without decrypting credentials for destination discovery. */
    public function credentialForSource(Source $source, string $remoteHost): ?GitCredential
    {
        if ($source->git_credential_id !== null) {
            $credential = $source->relationLoaded('gitCredential')
                ? $source->gitCredential
                : GitCredential::query()->find($source->git_credential_id);

            if ($credential === null) {
                throw new RuntimeException('Git sync refused: the linked credential no longer exists.');
            }

            if ($credential->organisation_id !== $source->organisation_id) {
                throw new RuntimeException('Git sync refused: the credential belongs to another organisation.');
            }

            if (strtolower($credential->host) !== strtolower($remoteHost)) {
                throw new RuntimeException('Git sync refused: the credential host does not match the repository.');
            }

            if ($credential->isExpired()) {
                throw new RuntimeException('Git sync refused: the linked credential has expired. Renew it under Settings → Sources → Connections.');
            }

            return $credential;
        }

        return null;
    }

    public function fromCredential(GitCredential $credential): ResolvedGitAuthData
    {
        $username = match ($credential->kind) {
            GitCredentialKindEnum::UsernameToken => (string) $credential->username,
            GitCredentialKindEnum::GithubFineGrained, GitCredentialKindEnum::HttpsToken => 'x-access-token',
        };

        return new ResolvedGitAuthData(
            username: $username,
            password: $credential->secret,
            credential: $credential,
        );
    }
}
