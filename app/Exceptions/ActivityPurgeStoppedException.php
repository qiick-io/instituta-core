<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The scheduled activity purge reached its deadline or a database timeout. The next run continues. */
final class ActivityPurgeStoppedException extends RuntimeException {}
