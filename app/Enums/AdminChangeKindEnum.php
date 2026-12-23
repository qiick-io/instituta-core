<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an agent may prepare and only a person confirms (#812). Shorter retention deletes entries for good:
 * it is the single exception to the rule that irreversible actions stay out of MCP.
 */
enum AdminChangeKindEnum: string
{
    case InviteUser = 'invite_user';
    case ChangeUserRoles = 'change_user_roles';
    case ChangeRolePermissions = 'change_role_permissions';
    case ShortenRetention = 'shorten_retention';
}
