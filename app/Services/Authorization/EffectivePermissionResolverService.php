<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use Qiick\Access\EffectivePermissionResolver;

/** Adapts the shared permission resolver to Instituta users and internal numeric role IDs. */
final readonly class EffectivePermissionResolverService
{
    public function __construct(private EffectivePermissionResolver $permissions) {}

    /** @return list<string> */
    public function permissionsFor(User $user): array
    {
        return $user->is_active ? $this->permissions->permissionsFor($user) : [];
    }

    public function hasPermission(User $user, string $permission): bool
    {
        return $user->is_active && $this->permissions->hasPermission($user, $permission);
    }

    public function hasAssignedPermission(User $user, string $permission): bool
    {
        return $user->is_active && $this->permissions->hasAssignedPermission($user, $permission);
    }

    /** @return list<string> */
    public function roleNamesFor(User $user): array
    {
        return $this->permissions->roleNamesFor($user);
    }

    /** @return list<int> */
    public function effectiveRoleIds(User $user): array
    {
        return array_map(intval(...), $this->permissions->effectiveRoleIds($user));
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->is_active && $this->permissions->isActorSuperAdmin($user);
    }

    /** Protects a target's global role even when its bypass is withheld or another user acts. */
    public function holdsSuperAdminRole(User $user): bool
    {
        return $this->permissions->holdsSuperAdminRole($user);
    }

    public function forget(User $user): void
    {
        $this->permissions->forget($user);
    }
}
