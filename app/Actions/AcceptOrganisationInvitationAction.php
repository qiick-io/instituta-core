<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Services\Authorization\RoleGrantService;
use App\Services\CredentialLockService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Consume a pending invitation for the signed-in user whose email matches: roles + perimeter.
 *
 * Side effects: Spatie roles (without revoking instance super-admin), brain grant, activity log.
 * The invitation is marked accepted in the same transaction as the membership grant.
 */
final class AcceptOrganisationInvitationAction
{
    public function __construct(
        private readonly SyncUserRolesAction $syncUserRoles,
        private readonly PrincipalDirectoryContract $principals,
        private readonly BrainGrantGovernanceService $governance,
        private readonly WriteBrainGrantAction $writeGrant,
        private readonly WriteResourceGrantAction $resourceGrants,
        private readonly GrantOrganisationAccessAction $grantOrganisationAccess,
        private readonly RoleGrantService $roleGrants,
        private readonly PermissionsTeamContextService $teamContext,
        private readonly PasswordPolicyService $passwords,
        private readonly CredentialLockService $locks,
    ) {}

    /**
     * @param  string|null  $password  set inside this transaction when completing enrollment
     */
    public function execute(string $plainToken, User $user, ?string $password = null): OrganisationInvitation
    {
        return DB::transaction(function () use ($plainToken, $user, $password): OrganisationInvitation {
            // Step 1 of the credential lock order (CredentialLockService) before any row lock: accepting
            // may reactivate a principal, which a deactivation must never interleave with.
            $this->locks->mutex();
            $invitation = $this->lockPendingInvitation($plainToken);
            $this->assertEmailMatches($invitation, $user);

            $organisation = $invitation->organisation;

            if ($organisation === null) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer available.'),
                ]);
            }

            $this->assertNotAlreadyMember($user, $organisation);
            $this->assertInviterStillMayGrant($invitation);
            $this->assertInvitationIssuedAfterInviteeOffboarding($invitation, $user);

            if ($password !== null) {
                if ($user->password !== null && $user->password !== '') {
                    throw ValidationException::withMessages([
                        'password' => __('A password is already set for this account.'),
                    ]);
                }

                $user->forceFill(['password' => $this->passwords->validatedHash($password, $user)])->save();
            } else {
                $this->assertHasCredentials($user);
            }

            $inviter = $invitation->invitedBy;

            if (! $inviter instanceof User) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer available.'),
                ]);
            }

            // Former members rejoin clean: drop prior grants, restore membership, then apply only this invite.
            $this->clearPriorMembershipAccess($user, $organisation);
            $this->reactivateOffboardedMembership($user, $organisation);
            $this->syncUserRoles->grantFromInvitation($user, $invitation->roles, $organisation->id, $inviter);
            $this->grantPerimeter($user, $organisation, $invitation);

            $invitation->forceFill(['accepted_at' => Date::now('UTC')])->save();

            activity()
                ->performedOn($organisation)
                ->causedBy($user)
                ->useLog('auth')
                ->event('organisation_invitation_accepted')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'public_id' => $invitation->public_id,
                    'user_public_id' => $user->public_id,
                ])
                ->log('Organisation invitation accepted');

            return $invitation->fresh(['organisation']) ?? $invitation;
        });
    }

    /**
     * Create the invitee account shell for a new-email invitation (no credentials yet).
     *
     * Throws when an account already exists so a TOCTOU race cannot log the link holder
     * into someone else's account. Side effects: user row with verified email and null password.
     */
    public function provisionInvitee(string $plainToken): User
    {
        return DB::transaction(function () use ($plainToken): User {
            $invitation = $this->lockPendingInvitation($plainToken);

            $existing = User::query()->where('email', $invitation->email)->first();

            if ($existing instanceof User) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer available.'),
                ]);
            }

            $localPart = Str::before($invitation->email, '@');
            $firstName = $localPart !== '' ? $localPart : 'Member';

            $user = (new User)->forceFill([
                'first_name' => $firstName,
                'last_name' => null,
                'username' => null,
                'email' => $invitation->email,
                'password' => null,
                'is_active' => true,
                'email_verified_at' => Date::now('UTC'),
            ]);
            $user->save();

            return $user;
        });
    }

    private function lockPendingInvitation(string $plainToken): OrganisationInvitation
    {
        $tokenHash = hash('sha256', $plainToken);
        $organisationId = OrganisationInvitation::query()->where('token_hash', $tokenHash)->value('organisation_id');

        if ($organisationId !== null) {
            Organisation::query()->whereKey($organisationId)->lockForUpdate()->exists();
        }

        $invitation = OrganisationInvitation::query()
            ->with(['organisation', 'company', 'product.company', 'invitedBy'])
            ->where('token_hash', $tokenHash)
            ->lockForUpdate()
            ->first();

        if ($invitation === null || ! hash_equals($invitation->token_hash, $tokenHash) || $invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        if ($invitation->expires_at->lte(Date::now('UTC'))) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        $roleConflict = $invitation->roleConflictMessage();

        if ($roleConflict !== null) {
            throw ValidationException::withMessages(['invitation' => $roleConflict]);
        }

        return $invitation;
    }

    private function assertEmailMatches(OrganisationInvitation $invitation, User $user): void
    {
        if (Str::lower((string) $user->email) !== Str::lower($invitation->email)) {
            throw ValidationException::withMessages([
                'invitation' => __('Sign in with the invited email address to accept this invitation.'),
            ]);
        }
    }

    private function assertNotAlreadyMember(User $user, Organisation $organisation): void
    {
        // Deactivated memberships do not block re-invite / accept (R8); forMember reactivates.
        $isMember = Principal::query()
            ->where('organisation_id', $organisation->getKey())
            ->where('user_id', $user->getKey())
            ->active()
            ->exists();

        if ($isMember) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }
    }

    private function assertInviterStillMayGrant(OrganisationInvitation $invitation): void
    {
        $inviter = $invitation->invitedBy;

        if (! $inviter instanceof User) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        // Offboarded inviters must not keep granting through leftover links (R3 / R4).
        if (! $inviter->is_active) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        $hasActiveMembership = Principal::query()
            ->where('organisation_id', $invitation->organisation_id)
            ->where('user_id', $inviter->getKey())
            ->active()
            ->exists();

        if (! $hasActiveMembership) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        // Role grants are team-scoped; evaluate the inviter in the invitation's organisation.
        $this->teamContext->setOrganisation($invitation->organisation_id);

        if (! $this->roleGrants->canGrantRoles($inviter, $invitation->roles)) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }
    }

    private function assertHasCredentials(User $user): void
    {
        $hasPassword = $user->password !== null && $user->password !== '';
        $hasPasskey = $user->passkeys()->exists();

        if (! $hasPassword && ! $hasPasskey) {
            throw ValidationException::withMessages([
                'invitation' => __('Set a password or passkey before joining.'),
            ]);
        }
    }

    /**
     * Leftover invites issued before the invitee was offboarded must not restore membership (Q1).
     */
    private function assertInvitationIssuedAfterInviteeOffboarding(OrganisationInvitation $invitation, User $user): void
    {
        $deactivatedAt = Principal::query()
            ->where('organisation_id', $invitation->organisation_id)
            ->where('user_id', $user->getKey())
            ->whereNotNull('deactivated_at')
            ->value('deactivated_at');

        if ($deactivatedAt === null) {
            return;
        }

        $invitationCreatedAt = $invitation->created_at;

        // Strictly before: a fresh invite issued in the same second as offboarding still counts.
        if ($invitationCreatedAt !== null && $invitationCreatedAt->lt(Date::parse($deactivatedAt))) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }
    }

    /**
     * Drop this principal's direct resource grants so a re-invite cannot revive an old perimeter (Q2).
     * Organisation Spatie roles are replaced by {@see SyncUserRolesAction::grantFromInvitation()}.
     */
    private function clearPriorMembershipAccess(User $user, Organisation $organisation): void
    {
        $principal = Principal::query()
            ->where('organisation_id', $organisation->getKey())
            ->where('user_id', $user->getKey())
            ->first();

        if (! $principal instanceof Principal) {
            return;
        }

        $publicIds = DB::table('resource_grants')
            ->where('principal_id', $principal->id)
            ->where('organisation_id', $organisation->getKey())
            ->whereNull('revoked_at')
            ->pluck('public_id')
            ->all();

        if ($publicIds === []) {
            return;
        }

        $this->governance->provision(function () use ($publicIds, $organisation): void {
            foreach ($publicIds as $publicId) {
                $this->resourceGrants->revoke((string) $publicId, $organisation->getKey(), 'invitation-rejoin');
            }
        });
    }

    /**
     * forMember only clears Offboarded; invitation accept also restores a bare deactivated_at
     * (tests and paths that set the stamp without a reason). Admin/owner/erasure stay.
     */
    private function reactivateOffboardedMembership(User $user, Organisation $organisation): void
    {
        // Under the mutex taken in execute(), lock the member's principal rows and decide on their
        // committed state, so an erasure or admin deactivation committed meanwhile is never undone.
        $principalIds = array_values(Principal::query()->useWritePdo()
            ->where('organisation_id', $organisation->getKey())
            ->where('user_id', $user->getKey())
            ->pluck('id')->all());
        $reactivatable = $this->locks->lock($principalIds, [])['principals']
            ->filter(fn (Principal $principal): bool => $principal->deactivated_at !== null
                && in_array($principal->getAttribute('deactivation_reason'), [null, DeactivationReasonEnum::Offboarded->value], true))
            ->modelKeys();

        Principal::query()->whereKey($reactivatable)->update([
            'deactivated_at' => null,
            'deactivation_reason' => null,
        ]);
    }

    private function grantPerimeter(User $user, Organisation $organisation, OrganisationInvitation $invitation): void
    {
        if ($invitation->product_id !== null) {
            $this->governance->provision(function () use ($user, $organisation, $invitation): Principal {
                $stored = $this->principals->forMember($user, $organisation->id, isProvisioning: true);
                $principal = Principal::query()->findOrFail($stored->id);
                $this->writeGrant->execute(
                    GrantSubjectEnum::Principal,
                    $principal->id,
                    $organisation->id,
                    new BrainGrantData(
                        $invitation->product_id,
                        ScopeTypeEnum::Product,
                        BrainRoleEnum::Member,
                        GrantOrganisationAccessAction::defaultVisibilityFor(BrainRoleEnum::Member),
                    ),
                    isProvisioning: true,
                );

                return $principal;
            });

            return;
        }

        if ($invitation->company_id !== null) {
            $this->governance->provision(function () use ($user, $organisation, $invitation): Principal {
                $stored = $this->principals->forMember($user, $organisation->id, isProvisioning: true);
                $principal = Principal::query()->findOrFail($stored->id);
                $this->writeGrant->execute(
                    GrantSubjectEnum::Principal,
                    $principal->id,
                    $organisation->id,
                    new BrainGrantData(
                        $invitation->company_id,
                        ScopeTypeEnum::Company,
                        BrainRoleEnum::Member,
                        GrantOrganisationAccessAction::defaultVisibilityFor(BrainRoleEnum::Member),
                    ),
                    isProvisioning: true,
                );

                return $principal;
            });

            return;
        }

        $this->grantOrganisationAccess->execute($user, $organisation, BrainRoleEnum::Member);
    }
}
