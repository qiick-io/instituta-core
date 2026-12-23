<?php

declare(strict_types=1);

namespace App\Enums;

/** How much care a proposed change needs. It orders the work and never approves anything. */
enum ProposalRiskEnum: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
}
