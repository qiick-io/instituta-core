<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A safe failure report for an interrupted sync transaction. */
final class SourceSyncChunkException extends RuntimeException
{
    public function __construct(public readonly string $phase, public readonly int $chunk)
    {
        parent::__construct("The database connection was lost during $phase (chunk $chunk). Retry the sync to finish publishing.");
    }
}
