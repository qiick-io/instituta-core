<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A source needs operator attention before a proposal can be published. */
final class ProposalTargetUnavailableException extends RuntimeException {}
