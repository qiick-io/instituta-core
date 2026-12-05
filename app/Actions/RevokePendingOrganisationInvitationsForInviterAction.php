<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\OrganisationInvitation;
use App\Models\User;

/**
 * Drop every pending invitation this user issued, optionally in one organisation.
 *
 * Used when the inviter is deactivated or loses membership so a leftover link cannot
 * still grant after offboarding. Side effects: activity log, then hard-delete.
 */
final class RevokePendingOrganisationInvitationsForInviterAction
{
    /**
     * @return int number of invitations revoked
     */
    public function execute(User $inviter, ?string $organisationId = null): int
    {
        $query = OrganisationInvitation::query()
            ->with('organisation')
            ->where('invited_by_user_id', $inviter->getKey())
            ->whereNull('accepted_at');

        if ($organisationId !== null) {
            $query->where('organisation_id', $organisationId);
        }

        $revokedCount = 0;

        foreach ($query->get() as $invitation) {
            $organisation = $invitation->organisation;

            if ($organisation !== null) {
                activity()
                    ->performedOn($organisation)
                    ->useLog('auth')
                    ->event('organisation_invitation_revoked')
                    ->withProperties([
                        'organisation_id' => $organisation->getKey(),
                        'public_id' => $invitation->public_id,
                        'reason' => 'inviter_offboarded',
                    ])
                    ->log('Organisation invitation revoked');
            }

            $invitation->delete();
            $revokedCount++;
        }

        return $revokedCount;
    }
}
