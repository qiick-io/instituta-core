<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\DocumentUploadRejectionEnum;
use RuntimeException;

/** An uploaded file that was refused before anything was stored. */
final class DocumentUploadRejectedException extends RuntimeException
{
    public function __construct(public readonly DocumentUploadRejectionEnum $reason)
    {
        parent::__construct('The document upload was refused: '.$reason->value.'.');
    }
}
