<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Delete a pending organisation invitation (revoke).
 *
 * Side effects: activity log, then hard-delete of the invitation row.
 */
final class RevokeOrganisationInvitationAction
{
    public function execute(
        Organisation $organisation,
        OrganisationInvitation $invitation,
        ?User $actor = null,
    ): void {
        if ($invitation->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation does not belong to the organisation.'),
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('An accepted invitation cannot be revoked.'),
            ]);
        }

        $activity = activity()
            ->performedOn($organisation)
            ->useLog('auth')
            ->event('organisation_invitation_revoked')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'public_id' => $invitation->public_id,
            ]);

        if ($actor instanceof User) {
            $activity->causedBy($actor);
        }

        $activity->log('Organisation invitation revoked');

        $invitation->delete();
    }
}
