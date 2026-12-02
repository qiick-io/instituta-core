<?php

declare(strict_types=1);

namespace App\Brain\Enums;

/** Predicates supported in the brain graph, including existing adapter wire values. */
enum ItemRelationEnum: string
{
    case LinksTo = 'links_to';
    case Embeds = 'embeds';
    case Supersedes = 'supersedes';
    case Implements = 'implements';
    case AppliesTo = 'applies_to';
    case Contradicts = 'contradicts';
    case DependsOn = 'depends_on';
    case References = 'references';
    case Clarifies = 'clarifies';
    case Related = 'related';
}
