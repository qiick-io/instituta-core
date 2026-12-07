<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Work prepared against superseded source settings must be read again before publication. */
final class SourceSyncSettingsChangedException extends RuntimeException {}
