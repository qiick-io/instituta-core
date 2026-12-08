<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\User;

/** Carries the operator's confirmation without passing their password beyond validation. */
final readonly class SourceTrustConfirmationData
{
    public function __construct(
        public User $actor,
        public string $fingerprint,
        public bool $isConfirmed,
        public bool $hasConfirmedPassword,
        public ?string $sourceName,
        public ?string $policyRequestId = null,
    ) {}
}
