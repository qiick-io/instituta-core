<?php

declare(strict_types=1);

namespace App\Brain\Enums;

/** Obligation of an applicable authoritative rule. */
enum RuleSeverityEnum: string
{
    case Must = 'must';
    case Should = 'should';
    case May = 'may';
}
