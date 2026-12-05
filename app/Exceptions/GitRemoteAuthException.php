<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\GitRemoteAuthFailureEnum;
use RuntimeException;
use Throwable;

/**
 * Sync or test stopped on a classified remote auth failure without exposing stderr (#496).
 */
final class GitRemoteAuthException extends RuntimeException
{
    public function __construct(
        public readonly GitRemoteAuthFailureEnum $failure,
        ?Throwable $previous = null,
    ) {
        parent::__construct($failure->safeMessage(), 0, $previous);
    }
}
