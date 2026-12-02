<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Creates or updates a user group and, when given, replaces its members and roles. The group
 * change is logged by the model, member and role changes as `members_synced` /
 * `roles_synced` activities (pivots are not model attributes).
 *
 * New organisation groups take the current Spatie permissions team as `organisation_id`.
 * Instance groups (`is_instance`) are never created here.
 *
 * Runs inside the last-super-admin guard: removing the last super-admin from a group that
 * carries the role, or the role from the group, is refused.
 *
 * Copied from externa-core (controller logic moved into an action).
 */
class SaveUserGroupAction
{
    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private SyncGroupBrainGrantsAction $syncBrainGrants,
        private EffectivePermissionResolverService $permissionResolver,
        private WriteResourceGroupAction $groups,
        private BrainGrantGovernanceService $governance,
    ) {}

    /**
     * @param  list<int>|null  $userIds  null keeps the current members
     * @param  list<int>|null  $roleIds  null keeps the current roles
     * @param  list<array{organisation_id: string, scope_type: string, scope_id: string, role: string, max_visibility: string|null, areas: list<string>, path_prefixes: list<string>}>|null  $brainAccess  null keeps it; members' grants follow (#258), with its limits (#334)
     *
     * @throws ValidationException under `user_ids` when no active super-admin would be left
     */
    public function execute(UserGroup $group, string $name, ?string $description, ?array $userIds, ?array $roleIds, ?array $brainAccess = null): UserGroup
    {
        return $this->superAdminGuard->preventLosingLastSuperAdmin(function () use ($group, $name, $description, $userIds, $roleIds, $brainAccess): UserGroup {
            // Members before and after the save: everyone whose group grants may change.
            $previousMembers = $group->exists ? $group->users()->get() : collect();

            if (! $group->exists) {
                $teamId = getPermissionsTeamId();

                if (! is_string($teamId) || $teamId === '') {
                    throw ValidationException::withMessages([
                        'name' => __('An organisation context is required to create a group.'),
                    ]);
                }

                $group->forceFill([
                    'organisation_id' => $teamId,
                    'is_instance' => false,
                ]);
            }

            $group->fill(['name' => $name, 'description' => $description])->save();

            if ($userIds !== null) {
                $this->governance->changeGroupAccess($group, $brainAccess !== null && $brainAccess !== [], function (bool $isProvisioning) use ($previousMembers, $group, $userIds): void {
                    foreach ($previousMembers as $member) {
                        if (! in_array($member->id, $userIds, true)) {
                            $this->groups->removeMember($group, $member);
                        }
                    }

                    foreach (User::query()->whereKey(array_diff($userIds, $previousMembers->pluck('id')->all()))->get() as $member) {
                        $this->groups->addMember($group, $member, isProvisioning: $isProvisioning);
                    }
                });

                activity()
                    ->performedOn($group)
                    ->event('members_synced')
                    ->withProperties(['user_ids' => $userIds])
                    ->log('Group members synced');
            }

            if ($roleIds !== null) {
                $this->governance->changeGroupAccess($group, false,
                    fn (bool $isProvisioning) => $this->groups->syncRoles($group, $roleIds, isProvisioning: $isProvisioning));

                activity()
                    ->performedOn($group)
                    ->event('roles_synced')
                    ->withProperties(['role_ids' => $roleIds])
                    ->log('Group roles synced');
            }

            if ($brainAccess !== null) {
                activity()
                    ->performedOn($group)
                    ->event('brain_access_synced')
                    ->withProperties(['brain_access' => $brainAccess])
                    ->log('Group brain access synced');
            }

            $affectedMembers = $previousMembers->merge($group->users()->get())->unique('id');

            if ($userIds !== null || $brainAccess !== null) {
                $this->syncBrainGrants->execute($group, $brainAccess);
            }

            // Drop warm permission relations so Gate checks in the same process see the new membership.
            foreach ($affectedMembers as $member) {
                $this->permissionResolver->forget($member);
            }

            return $group;
        }, 'user_ids');
    }
}
