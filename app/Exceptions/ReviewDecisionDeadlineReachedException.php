<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Rolls back a review write that crossed its application deadline before it could commit. */
final class ReviewDecisionDeadlineReachedException extends RuntimeException {}
