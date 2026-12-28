<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** Carries the shared limit to both MCP error text and HTTP throttle headers. */
final class ContractRateLimitedException extends ContractException
{
    public function __construct(string $message, public readonly int $limit, public readonly int $retryAfter)
    {
        parent::__construct(ContractErrorCodeEnum::RateLimited, $message.' Retry in '.$retryAfter.' seconds.');
    }
}
