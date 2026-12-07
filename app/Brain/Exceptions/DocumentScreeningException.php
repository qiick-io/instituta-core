<?php

declare(strict_types=1);

namespace App\Brain\Exceptions;

use RuntimeException;

/** Indicates a document that could not be screened for download. */
final class DocumentScreeningException extends RuntimeException {}
