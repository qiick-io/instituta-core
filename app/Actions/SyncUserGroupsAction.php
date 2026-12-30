<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Replaces the user groups of a user and logs a `groups_synced` activity (memberships are not
 * model attributes, so the model log misses them).
 *
 * Copied from externa-core (UserController::syncRolesAndGroups).
 */
class SyncUserGroupsAction
{
    public function __construct(
        private SyncGroupBrainGrantsAction $syncBrainGrants,
        private EffectivePermissionResolverService $permissionResolver,
        private BrainGrantGovernanceService $governance,
        private WriteResourceGroupAction $groups,
        private SuperAdminGuardService $roleGuard,
    ) {}

    /**
     * @param  list<int>  $groupIds  the seats wanted among the managed groups
     * @param  list<int>|null  $managedGroupIds  the groups whose seats may change (an organisation
     *                                           admin's, #434); null replaces every seat
     */
    public function execute(User $user, array $groupIds, ?array $managedGroupIds = null): void
    {
        // A trashed group's seats also matter when the form includes it in the managed set.
        $seats = array_map(intval(...), DB::table('user_group_user')->where('user_id', $user->id)->pluck('user_group_id')->all());
        $managedGroupIds ??= array_values(array_unique([...$groupIds, ...$seats]));

        foreach (UserGroup::withTrashed()->whereKey(array_values(array_diff(array_intersect($seats, $managedGroupIds), $groupIds)))->get() as $group) {
            if (! $group->is_instance) {
                $this->groups->removeMember($group, $user);
            }
        }

        foreach (UserGroup::query()->whereKey(array_values(array_diff(array_intersect($groupIds, $managedGroupIds), $seats)))->get() as $group) {
            if (! $group->is_instance) {
                $this->governance->changeGroupAccess($group, false, function (bool $isProvisioning) use ($group, $user): void {
                    $this->roleGuard->validateRoleWrite(
                        $user,
                        fn () => $this->groups->addMember($group, $user, isProvisioning: $isProvisioning),
                        'group_ids',
                        __('Deselect groups that grant organisation roles before assigning super-admin.'),
                    );
                    $this->syncBrainGrants->execute($group, null);
                });
            }
        }

        $this->permissionResolver->forget($user);

        $groupPublicIds = $groupIds === []
            ? []
            : UserGroup::withTrashed()->whereKey($groupIds)->pluck('public_id')->all();

        activity()
            ->performedOn($user)
            ->event('groups_synced')
            ->withProperties(['group_ids' => $groupPublicIds])
            ->log('User groups synced');
    }
}
