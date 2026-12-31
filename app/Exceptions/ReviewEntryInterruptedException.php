<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/** A lost database connection interrupted review entries. Their attempts go back to the budget when possible. */
final class ReviewEntryInterruptedException extends RuntimeException
{
    /** @param array<string, int> $unreturnedAttempts Attempts the database could not take back yet, by entry ID. */
    public function __construct(public readonly array $unreturnedAttempts, Throwable $previous)
    {
        parent::__construct('A lost database connection interrupted review entries.', 0, $previous);
    }
}
