<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\User;

/** The authenticated user's decision after the request verifies their current password. */
final readonly class SourcePersonalDataConfirmationData
{
    public function __construct(
        public User $actor,
        public bool $allowsPersonalData,
        public string $fingerprint,
        public ?string $policyRequestId = null,
    ) {}
}
