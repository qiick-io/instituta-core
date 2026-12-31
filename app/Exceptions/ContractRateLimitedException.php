<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** Carries the shared limit to both MCP error text and HTTP throttle headers. */
final class ContractRateLimitedException extends ContractException
{
    public const string REQUEST_ATTRIBUTE = 'instituta.mcp_retry_after';

    public function __construct(public readonly string $refusal, public readonly int $limit, public readonly int $retryAfter)
    {
        parent::__construct(ContractErrorCodeEnum::RateLimited, $refusal.' Retry in '.$retryAfter.' seconds.');
    }
}
