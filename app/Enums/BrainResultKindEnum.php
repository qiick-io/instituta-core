<?php

declare(strict_types=1);

namespace App\Enums;

/** What a context call returned, decided before any lesson is appended. */
enum BrainResultKindEnum: string
{
    case Governing = 'governing';
    case Evidence = 'evidence';
    case Empty = 'empty';
}
