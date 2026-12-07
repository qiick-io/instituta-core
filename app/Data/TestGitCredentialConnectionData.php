<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use LogicException;
use SensitiveParameter;

/**
 * Ephemeral payload for testing a Git credential against a repository (#496).
 */
readonly class TestGitCredentialConnectionData
{
    public function __construct(
        public string $host,
        public GitCredentialKindEnum $kind,
        public ?string $username,
        #[SensitiveParameter] public string $secret,
        public string $remoteUrl,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated, ?GitCredential $credential): self
    {
        $username = isset($validated['username']) && is_string($validated['username']) && trim($validated['username']) !== ''
            ? trim($validated['username'])
            : null;

        return new self(
            host: strtolower(trim((string) $validated['host'])),
            kind: GitCredentialKindEnum::from((string) $validated['kind']),
            username: $username,
            secret: (string) ($validated['secret'] ?? $credential->secret ?? throw new LogicException('A test credential requires a secret.')),
            remoteUrl: trim((string) $validated['remote_url']),
        );
    }
}
