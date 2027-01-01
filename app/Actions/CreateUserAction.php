<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Creates a dashboard user with the given roles and sends a link to verify mailbox ownership.
 * Only the operator-controlled first-admin bootstrap sets the verification timestamp.
 *
 * With an organisation, the user also gets a perimeter in it (person principal + grant) in
 * the same transaction, so they never sign in to an empty brain.
 *
 * Copied from excubia-app; the organisation step is Instituta's.
 */
class CreateUserAction
{
    public function __construct(
        private SyncUserRolesAction $syncRoles,
        private GrantOrganisationAccessAction $grantOrganisationAccess,
        private SyncUserGroupsAction $syncGroups,
        private PasswordPolicyService $passwords,
    ) {}

    /**
     * @param  list<string>  $roles  Application (Spatie) roles.
     * @param  list<int>|null  $groupIds  User groups to join; null joins none.
     * @param  bool  $shouldBootstrapSuperAdmin  Only the operator-controlled first-admin command opts in.
     */
    public function execute(
        string $firstName,
        ?string $lastName,
        ?string $username,
        string $email,
        string $password,
        array $roles,
        bool $isActive = true,
        ?Organisation $organisation = null,
        BrainRoleEnum $brainRole = BrainRoleEnum::Member,
        ?array $groupIds = null,
        bool $shouldBootstrapSuperAdmin = false,
    ): User {
        $connection = DB::connection();
        if ($shouldBootstrapSuperAdmin) {
            AccessAuthorityLockService::assertCommittedIsolation($connection);
        }

        return $connection->transaction(function () use ($firstName, $lastName, $username, $email, $password, $roles, $isActive, $organisation, $brainRole, $groupIds, $shouldBootstrapSuperAdmin, $connection): User {
            if ($shouldBootstrapSuperAdmin) {
                AccessAuthorityLockService::acquire($connection, shouldAdvance: false);
            }

            $user = (new User)->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'password' => $this->passwords->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username)),
                'is_active' => $isActive,
                'email_verified_at' => $shouldBootstrapSuperAdmin ? now() : null,
            ]);
            $user->save();
            $this->syncRoles->execute($user, $roles, $organisation?->id, $shouldBootstrapSuperAdmin);

            if ($groupIds !== null) {
                $this->syncGroups->execute($user, $groupIds);
            }

            if ($organisation instanceof Organisation) {
                $this->grantOrganisationAccess->execute($user, $organisation, $brainRole);
            }

            if (! $shouldBootstrapSuperAdmin) {
                $connection->afterCommit(static fn () => rescue(fn () => $user->sendEmailVerificationNotification()));
            }

            return $user;
        });
    }
}
