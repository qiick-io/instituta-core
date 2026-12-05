<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Services\Authorization\RoleGrantService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Rotate the invitation token, extend expiry, and re-send the email.
 *
 * Side effects: sends {@see OrganisationInvitationNotification} synchronously; activity log.
 * The resender must still be able to grant the invitation's roles (accept-time authority).
 */
final class ResendOrganisationInvitationAction
{
    public function __construct(
        private readonly RoleGrantService $roleGrants,
        private readonly PermissionsTeamContextService $teamContext,
    ) {}

    public function execute(
        Organisation $organisation,
        OrganisationInvitation $invitation,
        User $invitedBy,
    ): OrganisationInvitation {
        if ($invitation->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation does not belong to the organisation.'),
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('An accepted invitation cannot be resent.'),
            ]);
        }

        $this->teamContext->setOrganisation($organisation->getKey());

        if (! $this->roleGrants->canGrantRoles($invitedBy, $invitation->roles)) {
            throw ValidationException::withMessages([
                'invitation' => __('You cannot resend an invitation for roles you cannot grant.'),
            ]);
        }

        $plainToken = Str::random(40);
        $ttlDays = (int) config('instituta.invitations.ttl_days', 7);

        $invitation->forceFill([
            'token_hash' => hash('sha256', $plainToken),
            'invited_by_user_id' => $invitedBy->getKey(),
            'expires_at' => Date::now('UTC')->addDays($ttlDays),
        ])->save();

        $acceptUrl = route('invitations.accept', ['token' => $plainToken]);

        Notification::route('mail', $invitation->email)
            ->notify(new OrganisationInvitationNotification(
                $organisation,
                $acceptUrl,
                $invitedBy->locale,
            ));

        activity()
            ->performedOn($organisation)
            ->causedBy($invitedBy)
            ->useLog('auth')
            ->event('organisation_invitation_resent')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'public_id' => $invitation->public_id,
            ])
            ->log('Organisation invitation resent');

        return $invitation;
    }
}
