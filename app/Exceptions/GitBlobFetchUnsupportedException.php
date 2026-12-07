<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Allows a pinned fetch to recover when the server refuses direct requests for blobs. */
final class GitBlobFetchUnsupportedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The Git server refused to fetch blobs by object ID.');
    }
}
