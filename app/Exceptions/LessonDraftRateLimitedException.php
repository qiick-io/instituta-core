<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** A credential has to wait for a whole token before its next lesson submission. */
final class LessonDraftRateLimitedException extends ContractException
{
    public const string REFUSAL = 'This connection reached its lesson draft rate limit.';

    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(ContractErrorCodeEnum::RateLimited, self::REFUSAL.' Retry in '.$retryAfter.' seconds.');
    }
}
