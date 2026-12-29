<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Resources\SyncResourceRolesAction;

/**
 * Replaces the user's organisation-scoped Spatie roles and syncs instance super-admin
 * group membership. Role changes are not model attributes, so activity is logged here.
 *
 * Super-admin is never written to `model_has_roles` (teams require organisation_id).
 */
class SyncUserRolesAction
{
    public function __construct(
        private InstanceSuperAdminGroupService $instanceSuperAdmins,
        private PermissionsTeamContextService $teamContext,
        private SyncResourceRolesAction $resourceRoles,
        private BrainGrantGovernanceService $governance,
        private ActorResolverContract $actors,
        private SuperAdminGuardService $superAdminGuard,
        private BootstrapConsoleSuperAdminAction $bootstrapSuperAdmin,
    ) {}

    /**
     * @param  list<string>  $roles  role names (may include super-admin)
     * @param  string|null  $organisationId  required when any non-super-admin role is present
     * @param  bool  $shouldBootstrapSuperAdmin  Only the first-admin CLI path supplies this flag.
     */
    public function execute(User $user, array $roles, ?string $organisationId = null, bool $shouldBootstrapSuperAdmin = false): void
    {
        $wantsSuperAdmin = in_array(RoleEnum::SuperAdmin->value, $roles, true);
        $organisationRoles = array_values(array_filter(
            $roles,
            static fn (string $role): bool => $role !== RoleEnum::SuperAdmin->value,
        ));

        if ($wantsSuperAdmin && $organisationRoles !== []) {
            throw ValidationException::withMessages([
                'roles' => __('Select super-admin on its own.'),
            ]);
        }

        if ($organisationRoles !== [] && ($organisationId === null || $organisationId === '')) {
            throw ValidationException::withMessages([
                'roles' => __('Organisation-scoped roles require an organisation context when teams are enabled.'),
            ]);
        }

        if (! $wantsSuperAdmin && $this->superAdminGuard->isLastSuperAdmin($user)) {
            throw ValidationException::withMessages(['roles' => __('The last active super-admin must stay an active super-admin.')]);
        }

        if ($wantsSuperAdmin && $shouldBootstrapSuperAdmin) {
            $this->bootstrapSuperAdmin->execute($user);
        } else {
            $this->instanceSuperAdmins->sync($user, $wantsSuperAdmin);
        }

        if ($organisationId !== null && $organisationId !== '') {
            $this->syncOrganisationRoles($user, $organisationRoles, $organisationId);
        }

        $this->logRolesSynced($user, $organisationId, $wantsSuperAdmin);
    }

    /**
     * Grant organisation roles from an invitation without revoking instance super-admin.
     *
     * The write runs under the inviter as Auth so {@see BrainGrantGovernanceService}
     * applies the inviter's role ceiling (not the invitee's). Super-admin is granted only
     * when the invitation includes it, never revoked by acceptance.
     *
     * @param  list<string>  $roles
     */
    public function grantFromInvitation(User $user, array $roles, string $organisationId, User $inviter): void
    {
        $wantsSuperAdmin = in_array(RoleEnum::SuperAdmin->value, $roles, true);
        $organisationRoles = array_values(array_filter(
            $roles,
            static fn (string $role): bool => $role !== RoleEnum::SuperAdmin->value,
        ));

        if ($organisationRoles !== []) {
            $guard = Auth::guard();
            $previous = $guard->user();
            $guard->setUser($inviter);

            try {
                $this->syncOrganisationRoles($user, $organisationRoles, $organisationId, forceProvisioning: true);
            } finally {
                if ($previous instanceof User) {
                    $guard->setUser($previous);
                } else {
                    $guard->forgetUser();
                }
            }
        }

        if ($wantsSuperAdmin) {
            $this->instanceSuperAdmins->grant($user, $inviter);
        }

        $this->logRolesSynced($user, $organisationId, $wantsSuperAdmin);
    }

    /**
     * @param  list<string>  $organisationRoles
     */
    private function syncOrganisationRoles(
        User $user,
        array $organisationRoles,
        string $organisationId,
        bool $forceProvisioning = false,
    ): void {
        $this->teamContext->setOrganisation($organisationId);
        $roleIds = Role::query()->where('guard_name', 'web')->whereIn('name', $organisationRoles)
            ->where(fn ($definitions) => $definitions->whereNull('organisation_id')->orWhere('organisation_id', $organisationId))
            ->orderByRaw('CASE WHEN organisation_id IS NULL THEN 1 ELSE 0 END')->get()->unique('name')
            ->map(static fn (Role $role): int => (int) $role->id)->all();
        $roleIds = array_values($roleIds);
        $isProvisioning = $forceProvisioning || $this->actors->current()->user === null;

        if ($isProvisioning) {
            $this->governance->provision(fn () => $this->resourceRoles->execute($user, $roleIds, $organisationId, isProvisioning: true));
        } else {
            $this->resourceRoles->execute($user, $roleIds, $organisationId);
        }
    }

    private function logRolesSynced(User $user, ?string $organisationId, bool $isSuperAdmin): void
    {
        $syncedOrganisationRoles = $organisationId !== null && $organisationId !== ''
            ? $user->roles()->orderBy('name')->get(['id', 'name'])
            : collect();

        activity()
            ->performedOn($user)
            ->event('roles_synced')
            ->withProperties([
                'organisation_id' => $organisationId,
                'is_super_admin' => $isSuperAdmin,
                'role_ids' => $syncedOrganisationRoles->pluck('id')->values()->all(),
                'role_names' => $syncedOrganisationRoles->pluck('name')->values()->all(),
            ])
            ->log('User roles synced');
    }
}
