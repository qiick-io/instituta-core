<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Services\Authorization\RoleGrantService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\BrowserSessionService;

/**
 * Users are managed with `can-*-users`, but only users whose roles the actor could grant
 * (RoleGrantService): nobody edits or deletes a more powerful account. Nobody may delete
 * themselves, and the last active super-admin cannot be deleted.
 *
 * Copied from excubia-app. "Above" counts roles inherited through user groups too (the resolver).
 */
class UserPolicy
{
    public function __construct(
        private RoleGrantService $roleGrants,
        private SuperAdminGuardService $superAdminGuard,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionEnum::CanShowUsers->value);
    }

    public function create(User $actor): bool
    {
        return $actor->can(PermissionEnum::CanCreateUsers->value);
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->can(PermissionEnum::CanEditUsers->value) && $this->canTouch($actor, $target);
    }

    /**
     * Changing the account itself (login, profile, active state, password reset): `update`, and
     * for an account that also belongs to another organisation, the instance super-admin only
     * (#434). An organisation admin still manages its roles and seats in their organisation.
     */
    public function manageAccount(User $actor, User $target): bool
    {
        return $this->update($actor, $target) && ! $this->isSharedBeyondActor($actor, $target);
    }

    public function revokeSessions(User $actor, User $target): bool
    {
        return app(BrowserSessionService::class)->isManageable()
            && ! $actor->is($target)
            && ! app(EffectivePermissionResolverService::class)->holdsSuperAdminRole($target)
            && $this->manageAccount($actor, $target);
    }

    public function delete(User $actor, User $target): bool
    {
        return $actor->can(PermissionEnum::CanDeleteUsers->value)
            && $this->canTouch($actor, $target)
            // Deleting anonymises every principal and key of the account, in every organisation.
            && ! $this->isSharedBeyondActor($actor, $target)
            && ! $actor->is($target)
            && ! $this->superAdminGuard->isLastSuperAdmin($target);
    }

    /** The target holds no role the actor could not grant (super-admins pass). */
    /** Whether the target belongs to more than the organisation a non-super-admin actor manages. */
    private function isSharedBeyondActor(User $actor, User $target): bool
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        return $organisationId !== null && ($organisationId === '' || $target->belongsBeyond($organisationId));
    }

    private function canTouch(User $actor, User $target): bool
    {
        // Another organisation's user is out of reach, whatever the roles (#434).
        return $target->isVisibleTo($actor) && $this->roleGrants->isAtOrBelow($actor, $target);
    }
}
