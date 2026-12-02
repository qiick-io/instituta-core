<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\RoleGrantService;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use Qiick\Access\Groups\UserGroup;
use Qiick\Access\Groups\UserGroupPolicy as AccessUserGroupPolicy;

/** Maps group permissions and protects groups containing a role the actor cannot grant. */
final class UserGroupPolicy extends AccessUserGroupPolicy
{
    protected function permissionFor(string $ability): string
    {
        return match ($ability) {
            'view', 'viewAny' => PermissionEnum::CanShowGroups->value,
            'create' => PermissionEnum::CanCreateGroups->value,
            'update' => PermissionEnum::CanEditGroups->value,
            'delete' => PermissionEnum::CanDeleteGroups->value,
            'restore' => PermissionEnum::CanRestoreGroups->value,
            'forceDelete' => PermissionEnum::CanForceDeleteGroups->value,
            default => throw new LogicException('Unknown group policy ability.'),
        };
    }

    protected function allowsProductRules(Authenticatable $actor, string $ability, ?UserGroup $group): bool
    {
        return $actor instanceof User && ($group === null || $ability === 'view'
            || app(RoleGrantService::class)->canGrantGroups($actor, [(int) $group->getKey()]));
    }
}
