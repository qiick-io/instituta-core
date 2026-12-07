<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\SourceProviderEnum;
use SensitiveParameter;

/** Carries the location and an optional write-only credential candidate for the access check. */
final readonly class SourceAccessRequestData
{
    /** @param array<string, mixed> $validated */
    public static function fromValidated(array $validated): self
    {
        return new self(
            SourceProviderEnum::from((string) $validated['provider']),
            (string) ($validated['remote_url'] ?? $validated['local_path']),
            $validated['secret'] ?? null,
            $validated['username'] ?? null,
            $validated['expires_at'] ?? null,
        );
    }

    public function __construct(
        public SourceProviderEnum $provider,
        public string $location,
        #[SensitiveParameter] public ?string $secret = null,
        public ?string $username = null,
        public ?string $expiresAt = null,
    ) {}
}
