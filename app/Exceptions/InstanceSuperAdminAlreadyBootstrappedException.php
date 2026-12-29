<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The installation already has or previously bootstrapped instance super-admin authority. */
final class InstanceSuperAdminAlreadyBootstrappedException extends RuntimeException {}
