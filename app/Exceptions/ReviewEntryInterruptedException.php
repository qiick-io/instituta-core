<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/** A lost database connection interrupted one review entry. Its attempt is returned to the budget when possible. */
final class ReviewEntryInterruptedException extends RuntimeException
{
    public function __construct(
        public readonly string $entryId,
        public readonly int $attempt,
        public readonly bool $isAttemptReturned,
        Throwable $previous,
    ) {
        parent::__construct('A lost database connection interrupted a review entry.', 0, $previous);
    }
}
