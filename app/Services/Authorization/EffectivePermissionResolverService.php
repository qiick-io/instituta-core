<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\PermissionEnum;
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

    /**
     * Whether a credential made by this person may use the permission now. A super-admin's ceiling is the
     * listed permissions. The bypass itself stays withheld from credentials.
     */
    public function isWithinOwnerCeiling(User $owner, PermissionEnum $permission): bool
    {
        return $owner->is_active && $this->permissions->isWithinOwnerCeiling($owner, $permission->value, shouldBypassCache: true);
    }

    /**
     * Whether the person behind a credential is a super-admin now, for one named check on what a tool
     * may show. It grants no policy or permission, unlike `isSuperAdmin()`, which refuses credentials.
     */
    public function isOwnerSuperAdmin(User $owner): bool
    {
        return $owner->is_active && $this->permissions->isSuperAdmin($owner);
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
