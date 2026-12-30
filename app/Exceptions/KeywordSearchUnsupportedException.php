<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The current database has no keyword-search driver. */
final class KeywordSearchUnsupportedException extends RuntimeException {}
