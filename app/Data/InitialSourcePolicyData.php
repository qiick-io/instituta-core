<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Enums\TrustLevelEnum;
use App\Models\User;

/** Initial settings after the request verifies the actor and the route consumes their identity confirmation. */
final readonly class InitialSourcePolicyData
{
    public function __construct(
        public User $actor,
        public TrustLevelEnum $trust,
        public bool $allowsPersonalData,
        public bool $hasConfirmedIdentity,
        public ?string $sourceNameConfirmation,
    ) {}
}
