<?php

declare(strict_types=1);

namespace App\Enums;

/** What confirming a decision set did with one entry. A failed or unticked entry stays open. */
enum ReviewEntryResultEnum: string
{
    case Applied = 'applied';
    case Failed = 'failed';
    case Unticked = 'unticked';
}
