<?php

declare(strict_types=1);

namespace App\Brain\Exceptions;

use RuntimeException;

/** Indicates a document whose text cannot be screened within the reader's limits. */
final class DocumentScanLimitException extends RuntimeException {}
