<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** A credential has to wait for a whole token before its next lesson submission. */
final class LessonDraftRateLimitedException extends ContractException
{
    public const string REQUEST_ATTRIBUTE = 'instituta.lesson_draft_rate_limit';

    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(ContractErrorCodeEnum::RateLimited, 'This connection reached its lesson draft rate limit. Retry in '.$retryAfter.' seconds.');
    }
}
