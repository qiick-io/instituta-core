<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A terminal move failure with an operator-safe reason. */
final class SourceScopeRewriteException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
