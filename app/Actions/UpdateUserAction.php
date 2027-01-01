<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\PrincipalLifecycleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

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
        private PrincipalLifecycleService $principals,
        private RevokeMcpOAuthAfterAccountChangeAction $revokeOAuth,
        private McpOAuthGrantService $oauthGrants,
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
        $authenticatedUser = Auth::user();
        $actor = $authenticatedUser instanceof User ? $authenticatedUser : null;

        // The OAuth sweep takes its client locks outside the activation transaction.
        $isOAuthCleanupComplete = ! $isActive || $user->is_active || ! $this->oauthGrants->hasActiveForUser($user)
            || $this->revokeOAuth->executeForInactiveAccount($user, actor: $actor);

        return $this->superAdminGuard->preventLosingLastSuperAdmin(function () use ($user, $firstName, $lastName, $username, $email, $password, $roles, $isActive, $groupIds, $organisationId, $managedGroupIds, $isOAuthCleanupComplete, $actor): User {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($current->email !== $user->email) {
                throw ValidationException::withMessages(['email' => __('The email address changed. Reload the page and try again.')]);
            }

            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'is_active' => $isActive,
            ]);

            $isEmailChanged = $user->isDirty('email');
            if ($isEmailChanged || $password !== null) {
                app(NotifyAccountConfirmationChangedAction::class)->execute($current, $isEmailChanged);
            }

            if ($password !== null) {
                $user->password = $this->passwords->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username));
            }

            $isActivationChanged = $user->isDirty('is_active');
            // A concurrent request may have already applied this change while holding the mutex.
            $isActivationTransition = $isActivationChanged && User::query()->whereKey($user->id)->where('is_active', ! $isActive)->exists();
            if ($isActivationTransition) {
                if ($isActive && (! $isOAuthCleanupComplete || $this->oauthGrants->hasActiveForUser($user))) {
                    throw ValidationException::withMessages(['is_active' => __('Connected app revocation is incomplete. Try reactivating the account again.')]);
                }

                // Reactivation also catches keys left by accounts deactivated before revocation was added.
                $this->principals->revokeApiKeysForUser($user, $actor);
            } elseif ($password !== null) {
                app(ForgetIdempotencyKeysAction::class)->forAccountRecovery($user, $actor ?? $user);
            }

            if ($password !== null || (! $isActive && $isActivationChanged)) {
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

            if ($isActivationTransition && ! $isActive) {
                $user->getConnection()->afterCommit(fn () => $this->revokeOAuth->executeForInactiveAccount($user, actor: $actor));
            } elseif ($password !== null) {
                $user->getConnection()->afterCommit(fn () => $this->revokeOAuth->execute($user, RevocationReasonEnum::SessionsRevoked, actor: $actor));
            }

            return $user;
        });
    }
}
