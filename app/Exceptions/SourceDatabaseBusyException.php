<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Lets a queued source sync yield between committed phases without publishing a partial vault. */
final class SourceDatabaseBusyException extends RuntimeException {}
