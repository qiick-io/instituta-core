<?php

declare(strict_types=1);

namespace App\Enums;

/** How a client label may appear in a breakdown, so that no label points at one person. */
enum ClientTypeDisplayEnum: string
{
    case Own = 'own';
    /** Added up with the other small labels. */
    case Small = 'small';
    /** The organisation is too small for any breakdown. */
    case Hidden = 'hidden';
}
