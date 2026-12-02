<?php

declare(strict_types=1);

namespace App\Brain\Enums;

/** Distinguishes author-supplied predicates from links inferred by a reader. */
enum ItemRelationOriginEnum: string
{
    case Explicit = 'explicit';
    case Derived = 'derived';
}
