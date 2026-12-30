<?php

declare(strict_types=1);

namespace App\Exceptions;

use PDOException;

/** Keeps the original read error in the chain while reporting the retry's driver status. */
final class VaultReadRetryException extends PDOException
{
    public function __construct(public readonly PDOException $retryFailure, PDOException $readFailure)
    {
        parent::__construct('The vault read failed after reconnecting.', previous: $readFailure);
        $this->code = $retryFailure->getCode();
        $this->errorInfo = $retryFailure->errorInfo;
    }
}
