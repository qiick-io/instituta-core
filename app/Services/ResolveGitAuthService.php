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
        if ($source->connection_id !== null) {
            $credential = GitCredential::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
                ->where('state', 'active')->find($source->connection_id);

            if ($credential === null) {
                throw new RuntimeException('Git sync refused: the linked credential no longer exists.');
            }

            if (strtolower($credential->host) !== strtolower($remoteHost)) {
                throw new RuntimeException('Git sync refused: the credential host does not match the repository.');
            }

            if ($credential->isExpired()) {
                throw new RuntimeException('Git sync refused: the linked credential has expired. Renew it under Settings → Sources → Connections.');
            }

            return $credential;
        }

        if ($source->access_mode === 'connection') {
            throw new RuntimeException('Git sync refused: reconnect this source under Settings → Sources.');
        }

        return null;
    }

    public function fromCredential(GitCredential $credential): ResolvedGitAuthData
    {
        $username = match ($credential->kind) {
            GitCredentialKindEnum::UsernameToken => $credential->username,
            GitCredentialKindEnum::GithubFineGrained, GitCredentialKindEnum::HttpsToken => 'x-access-token',
        };
        $password = $credential->secret;

        if ($username === null || $username === '' || $password === null || $password === '') {
            throw new RuntimeException('Git sync refused: the linked credential is incomplete.');
        }

        return new ResolvedGitAuthData(
            username: $username,
            password: $password,
            credential: $credential,
        );
    }
}
