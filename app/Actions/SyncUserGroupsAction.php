<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the user groups of a user and logs a `groups_synced` activity (memberships are not
 * model attributes, so the model log misses them).
 *
 * Copied from externa-core (UserController::syncRolesAndGroups).
 */
class SyncUserGroupsAction
{
    public function __construct(
        private ReconcileGroupBrainAccessAction $reconcileBrainAccess,
        private EffectivePermissionResolverService $permissionResolver,
    ) {}

    /**
     * @param  list<int>  $groupIds  the seats wanted among the managed groups
     * @param  list<int>|null  $managedGroupIds  the groups whose seats may change (an organisation
     *                                           admin's, #434); null replaces every seat
     */
    public function execute(User $user, array $groupIds, ?array $managedGroupIds = null): void
    {
        if ($managedGroupIds === null) {
            $user->groups()->sync($groupIds);
        } else {
            // Read the pivot itself: the relation hides trashed groups, whose seats must survive.
            $seatedGroupIds = array_map(intval(...), DB::table('user_group_user')->where('user_id', $user->id)->pluck('user_group_id')->all());
            $user->groups()->detach(array_values(array_diff(array_intersect($seatedGroupIds, $managedGroupIds), $groupIds)));
            $user->groups()->attach(array_values(array_diff(array_intersect($groupIds, $managedGroupIds), $seatedGroupIds)));
        }

        $this->permissionResolver->forget($user);
        // The user's group-given brain grants follow their groups (#258).
        $this->reconcileBrainAccess->execute([$user]);

        activity()
            ->performedOn($user)
            ->event('groups_synced')
            ->withProperties(['group_ids' => $groupIds])
            ->log('User groups synced');
    }
}
