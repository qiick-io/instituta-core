<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Rules\RecordIdRule;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Permission;

/**
 * "You can only grant what you hold" (excubia-app #151). A super-admin grants anything.
 * Anyone else may grant a permission they hold, and a role whose permissions they all hold,
 * with two exceptions: `super-admin` is granted only by super-admins, and `admin` only by
 * holders of the `admin` role.
 *
 * The same rule decides who may manage whom: users whose roles the actor could not grant
 * are "above" the actor and cannot be edited or deleted by them.
 *
 * Permission resolution relies on the scoped EffectivePermissionResolverService.
 */
class RoleGrantService
{
    public function __construct(private EffectivePermissionResolverService $permissionResolver) {}

    /**
     * Role names the actor may grant, in name order.
     *
     * @return list<string>
     */
    public function grantableRoleNames(User $actor): array
    {
        return array_values($this->grantableNamedRoles($actor)->pluck('name')->all());
    }

    /** @return Collection<int, Role> */
    public function grantableNamedRoles(User $actor): Collection
    {
        $roles = $this->visibleRoles($actor);

        // A named assignment resolves the organisation's definition before the global one.
        return $this->filterGrantableRoles($actor, $roles->unique('name'));
    }

    /**
     * The role definitions the actor may grant, in name order: each judged on its own
     * permissions, so a grant is checked on the same definition that is assigned (#434).
     *
     * @return Collection<int, Role>
     */
    public function grantableRoles(User $actor): Collection
    {
        return $this->filterGrantableRoles($actor, $this->visibleRoles($actor));
    }

    /** @return Collection<int, Role> */
    private function visibleRoles(User $actor): Collection
    {
        return Role::query()->visibleTo($actor)->where('guard_name', 'web')->with('permissions:id,name')
            ->orderBy('name')->orderByRaw('CASE WHEN organisation_id IS NULL THEN 1 ELSE 0 END')->get();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    private function filterGrantableRoles(User $actor, Collection $roles): Collection
    {
        if ($this->permissionResolver->isSuperAdmin($actor)) {
            return $roles->values();
        }

        $heldRoles = $this->permissionResolver->roleNamesFor($actor);
        $heldPermissions = $this->permissionResolver->permissionsFor($actor);

        return $roles
            ->filter(fn (Role $role): bool => $role->name !== RoleEnum::SuperAdmin->value
                && ($role->name !== RoleEnum::Admin->value || in_array(RoleEnum::Admin->value, $heldRoles, true))
                && $role->permissions->every(fn (Permission $permission): bool => in_array($permission->name, $heldPermissions, true)))
            ->values();
    }

    /**
     * Whether the actor may grant (or take away) every one of these roles.
     *
     * @param  list<string>  $roleNames
     */
    public function canGrantRoles(User $actor, array $roleNames): bool
    {
        return array_diff($roleNames, $this->grantableRoleNames($actor)) === [];
    }

    /**
     * Whether the actor may grant every role the given user groups carry (trashed groups
     * included): joining a group grants its roles, so it follows the same rule. A list with an
     * unreadable ID is refused, so the check never covers fewer groups than the write.
     *
     * @param  array<int, mixed>  $groupIds
     */
    public function canGrantGroups(User $actor, array $groupIds): bool
    {
        $ids = RecordIdRule::parseList($groupIds);

        if ($ids === null) {
            return false;
        }

        $groupRoleIds = Role::query()
            ->whereIn('id', fn ($query) => $query->select('role_id')
                ->from('user_group_role')
                ->whereIn('user_group_id', $ids))
            ->pluck('id')
            ->map(intval(...))
            ->all();

        // By definition, not by name: a role sharing a grantable role's name is not grantable (#434).
        return array_diff($groupRoleIds, $this->grantableRoles($actor)->pluck('id')->map(intval(...))->all()) === [];
    }

    /**
     * Whether the actor holds every one of these permissions (super-admins hold all).
     *
     * @param  list<string>  $permissionNames
     */
    public function canGrantPermissions(User $actor, array $permissionNames): bool
    {
        return array_diff($permissionNames, $this->permissionResolver->permissionsFor($actor)) === [];
    }

    /**
     * Whether the actor could grant every role the target holds.
     * Instance super-admins are only manageable by other instance super-admins.
     */
    public function isAtOrBelow(User $actor, User $target): bool
    {
        if ($this->permissionResolver->isSuperAdmin($actor)) {
            return true;
        }

        if ($this->permissionResolver->isSuperAdmin($target)) {
            return false;
        }

        return array_diff($this->permissionResolver->effectiveRoleIds($target), $this->grantableRoles($actor)->modelKeys()) === [];
    }
}
