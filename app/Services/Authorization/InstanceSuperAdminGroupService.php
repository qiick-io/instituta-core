<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\SuperAdminGuard;
use Spatie\Permission\PermissionRegistrar;

/**
 * Grants and revokes instance-wide super-admin through a fixed user group.
 *
 * With Spatie teams on, `model_has_roles.organisation_id` is NOT NULL, so an instance
 * super-admin cannot be a direct Spatie assignment (core hardening). The group is marked
 * `is_instance=true` with a null `organisation_id` — attributes no organisation admin can
 * set through the UI — and {@see EffectivePermissionResolverService::isSuperAdmin()} reads
 * that flag, not the display name.
 */
final class InstanceSuperAdminGroupService
{
    public const GROUP_NAME = 'Instance Super Admins';

    public function __construct(
        private readonly EffectivePermissionResolverService $permissionResolver,
        private readonly PermissionRegistrar $permissionRegistrar,
        private readonly WriteResourceGroupAction $groups,
        private readonly ActorResolverContract $actors,
        private readonly TeamContextContract $teams,
        private readonly SuperAdminGuard $superAdmins,
    ) {}

    /**
     * An already-authorized invitation may carry its inviter's authority. The
     * demo seeder also supplies the administrator it just bootstrapped.
     *
     * @throws ValidationException when existing role assignments block the grant
     */
    public function grant(User $user, ?User $authorizingAdmin = null): void
    {
        $grant = function (?UserGroup $group) use ($user): void {
            $actor = $this->actors->current()->user;
            if ($actor instanceof User) {
                $this->permissionResolver->forget($actor);
            }

            if (! $this->superAdmins->canManageSuperAdmins($actor)) {
                throw new AuthorizationException;
            }

            $group ??= new UserGroup;
            $group->forceFill([
                'name' => self::GROUP_NAME,
                'organisation_id' => null,
                'is_instance' => true,
                'description' => 'Instance-wide super-admin membership. Not a Spatie team assignment.',
            ])->save();

            $this->permissionRegistrar->forgetCachedPermissions();
            $role = Role::findByName(RoleEnum::SuperAdmin->value, config('auth.defaults.guard', 'web'));
            $roleIds = $group->roles()->allRelatedIds()->map(intval(...));

            if (! $roleIds->contains($role->getKey())) {
                $this->groups->syncRoles($group, array_values($roleIds->push((int) $role->getKey())->all()));
            }

            if ($group->members()->whereKey($user->getKey())->exists()) {
                return;
            }

            try {
                $this->groups->addMember($group, $user);
            } catch (ExclusiveSuperAdminException) {
                throw ValidationException::withMessages([
                    'roles' => __('Remove this user’s organisation roles and any group memberships that grant them before assigning super-admin.'),
                ]);
            }
        };

        if ($authorizingAdmin === null) {
            $this->write($user, $grant);

            return;
        }

        if ($this->actors->current()->isApiActor()) {
            throw new AuthorizationException;
        }

        $guard = Auth::guard();
        $previousUser = $guard->user();
        $context = app(AccessContext::class);
        $context->push(new ActorContextData(ActorKindEnum::WebSession, $authorizingAdmin));
        $guard->setUser($authorizingAdmin);

        try {
            $this->write($user, $grant);
        } finally {
            if ($previousUser !== null) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
            $context->pop();
        }
    }

    /**
     * Remove the user from the instance super-admin group (idempotent).
     */
    public function revoke(User $user): void
    {
        $this->write($user, function (?UserGroup $group) use ($user): void {
            if ($group?->members()->whereKey($user->getKey())->exists()) {
                $this->groups->removeMember($group, $user);
            }
        });
    }

    /**
     * Sync membership to match whether the user should be an instance super-admin.
     */
    public function sync(User $user, bool $shouldBeSuperAdmin): void
    {
        if ($shouldBeSuperAdmin) {
            $this->grant($user);

            return;
        }

        $this->revoke($user);
    }

    /**
     * Instance writes use the null team. Take the authority lock before reading
     * the group or a membership so a role sync cannot race a promotion.
     *
     * @param  Closure(?UserGroup): void  $change
     */
    private function write(User $user, Closure $change): void
    {
        $connection = $user->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $previousTeam = $this->teams->currentId();
        $this->teams->switchTo(null);

        try {
            $connection->transaction(function () use ($change, $connection): void {
                AccessAuthorityLockService::acquire($connection, shouldAdvance: false);
                $change(UserGroup::query()->where('is_instance', true)->lockForUpdate()->first());
            });
        } finally {
            $this->teams->switchTo($previousTeam);
            $this->permissionResolver->forget($user);
        }
    }
}
