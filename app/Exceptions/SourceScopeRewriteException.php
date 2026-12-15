<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** An interrupted move with an operator-safe reason. */
final class SourceScopeRewriteException extends RuntimeException
{
    public const string ROWS_REMAIN = 'move_rows_remaining';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
