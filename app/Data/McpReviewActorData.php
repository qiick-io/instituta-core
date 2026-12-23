<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\PerimeterData;
use App\Models\ApiKey;
use App\Models\User;

/**
 * Who acts in an MCP review or admin call: the credential with its perimeter, and the owner who created it
 * with their own current perimeter. What either cannot read stays hidden.
 */
final readonly class McpReviewActorData
{
    public function __construct(
        public ApiKey $key,
        public PerimeterData $keyPerimeter,
        public User $person,
        public PerimeterData $personPerimeter,
    ) {}
}
