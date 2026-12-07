<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ResolvedGitAuthData;
use App\Enums\GitCredentialKindEnum;
use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use App\Models\Source;
use RuntimeException;

/**
 * Picks the credential or env fallback for a source sync without putting secrets on argv (#492).
 */
final class ResolveGitAuthService
{
    /**
     * @throws RuntimeException When a linked credential is unusable or GitHub has no token.
     */
    public function forSource(Source $source, string $remoteHost): ?ResolvedGitAuthData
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
                throw new RuntimeException('Git sync refused: the linked credential has expired. Renew it under Settings → Integrations.');
            }

            return $this->fromCredential($credential);
        }

        if ($source->provider === SourceProviderEnum::Github && strtolower($remoteHost) === 'github.com') {
            $auth = $this->githubFallback();

            if ($auth === null) {
                throw new RuntimeException('GitHub sync refused: configure a Git credential or INSTITUTA_GITHUB_TOKEN.');
            }

            return $auth;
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

    /** The instance fallback only applies to the GitHub provider on github.com. */
    public function githubFallback(): ?ResolvedGitAuthData
    {
        $token = config('instituta.ingest.github_token');

        if (! is_string($token) || trim($token) === '') {
            return null;
        }

        return new ResolvedGitAuthData(username: 'x-access-token', password: trim($token));
    }
}
