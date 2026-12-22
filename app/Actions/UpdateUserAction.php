<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Updates a dashboard user. A null password keeps the current one.
 *
 * Copied from excubia-app.
 */
class UpdateUserAction
{
    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private SyncUserRolesAction $syncRoles,
        private SyncUserGroupsAction $syncGroups,
        private PasswordPolicyService $passwords,
        private RevokeBrowserSessionsAction $revokeBrowserSessions,
    ) {}

    /**
     * @param  list<string>  $roles
     * @param  list<int>|null  $groupIds  null keeps the current user groups
     * @param  string|null  $organisationId  Spatie team for non-super-admin roles
     * @param  list<int>|null  $managedGroupIds  the groups whose seats may change; null for all
     *
     * @throws ValidationException when the change would leave no active super-admin
     */
    public function execute(
        User $user,
        string $firstName,
        ?string $lastName,
        ?string $username,
        string $email,
        ?string $password,
        array $roles,
        bool $isActive,
        ?array $groupIds = null,
        ?string $organisationId = null,
        ?array $managedGroupIds = null,
    ): User {
        return $this->superAdminGuard->preventLosingLastSuperAdmin(function () use ($user, $firstName, $lastName, $username, $email, $password, $roles, $isActive, $groupIds, $organisationId, $managedGroupIds): User {
            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'is_active' => $isActive,
            ]);

            if ($password !== null) {
                $user->password = $this->passwords->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username));
            }

            if ($password !== null || (! $isActive && $user->isDirty('is_active'))) {
                $this->revokeBrowserSessions->afterCredentialsChange($user);
            } else {
                $user->save();
            }

            $resolvedOrganisationId = $organisationId
                ?? (is_string(getPermissionsTeamId()) ? (string) getPermissionsTeamId() : null)
                ?? $user->principals()->where('type', Principal::HUMAN_TYPE)->orderBy('id')->value('organisation_id');

            $this->syncRoles->execute(
                $user,
                $roles,
                is_string($resolvedOrganisationId) && $resolvedOrganisationId !== '' ? $resolvedOrganisationId : null,
            );

            if ($groupIds !== null) {
                $this->syncGroups->execute($user, $groupIds, $managedGroupIds);
            }

            return $user;
        });
    }
}
