<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\PerimeterData;
use App\Models\ApiKey;
use App\Models\User;

/**
 * Who acts in an MCP source call: the key with its perimeter, and the person who created it with
 * their own current perimeter in the same scope. Every check uses both, resolved per call.
 */
final readonly class McpSourceActorData
{
    public function __construct(
        public ApiKey $key,
        public PerimeterData $keyPerimeter,
        public User $person,
        public PerimeterData $personPerimeter,
        public bool $canManage,
    ) {}
}
