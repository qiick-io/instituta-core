<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/** Identifies denied key permissions so issuing surfaces can report them on the scope field. */
final class ApiKeyScopeException extends InvalidArgumentException
{
    public function __construct(string $message, public readonly string $field = 'scopes')
    {
        parent::__construct($message);
    }
}
