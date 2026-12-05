<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GitCredentialKindEnum;
use Carbon\CarbonImmutable;

/**
 * Validated create/update payload for an organisation Git credential (#492).
 */
readonly class GitCredentialFormData
{
    public function __construct(
        public string $name,
        public string $host,
        public GitCredentialKindEnum $kind,
        public ?string $username,
        public ?string $secret,
        public CarbonImmutable $expiresAt,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated, bool $requiresSecret): self
    {
        $secret = isset($validated['secret']) && is_string($validated['secret']) && $validated['secret'] !== ''
            ? $validated['secret']
            : null;

        if ($requiresSecret && $secret === null) {
            throw new \InvalidArgumentException('A secret is required when creating a Git credential.');
        }

        $username = isset($validated['username']) && is_string($validated['username']) && trim($validated['username']) !== ''
            ? trim($validated['username'])
            : null;

        return new self(
            name: trim((string) $validated['name']),
            host: strtolower(trim((string) $validated['host'])),
            kind: GitCredentialKindEnum::from((string) $validated['kind']),
            username: $username,
            secret: $secret,
            expiresAt: CarbonImmutable::parse((string) $validated['expires_at'])->endOfDay(),
        );
    }
}
