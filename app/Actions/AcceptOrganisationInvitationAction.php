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
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\PrincipalDirectory;

/**
 * Consume a pending invitation for the signed-in user whose email matches: roles + perimeter.
 *
 * Side effects: Spatie roles, brain grant, activity log. The invitation is marked accepted
 * in the same transaction as the membership grant.
 */
final class AcceptOrganisationInvitationAction
{
    public function __construct(
        private readonly SyncUserRolesAction $syncUserRoles,
        private readonly PrincipalDirectory $principals,
        private readonly BrainGrantGovernanceService $governance,
        private readonly WriteBrainGrantAction $writeGrant,
        private readonly GrantOrganisationAccessAction $grantOrganisationAccess,
    ) {}

    public function execute(string $plainToken, User $user): OrganisationInvitation
    {
        return DB::transaction(function () use ($plainToken, $user): OrganisationInvitation {
            $invitation = $this->lockPendingInvitation($plainToken);
            $this->assertEmailMatches($invitation, $user);

            $organisation = $invitation->organisation;

            if ($organisation === null) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer available.'),
                ]);
            }

            $this->syncUserRoles->execute($user, $invitation->roles, $organisation->id);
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
     * The invitation stays pending until {@see execute()} runs after a password or passkey
     * is registered. Side effects: user row with verified email and null password.
     */
    public function provisionInvitee(string $plainToken): User
    {
        return DB::transaction(function () use ($plainToken): User {
            $invitation = $this->lockPendingInvitation($plainToken);

            $existing = User::query()->where('email', $invitation->email)->first();

            if ($existing instanceof User) {
                return $existing;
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
            ->with(['organisation', 'company', 'product.company'])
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
