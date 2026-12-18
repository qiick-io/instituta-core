<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\User;

/** Carries the operator's confirmation and whether the route consumed their identity confirmation. */
final readonly class SourceTrustConfirmationData
{
    public function __construct(
        public User $actor,
        public string $fingerprint,
        public bool $isConfirmed,
        public bool $hasConfirmedIdentity,
        public ?string $sourceName,
        public ?string $policyRequestId = null,
    ) {}
}
