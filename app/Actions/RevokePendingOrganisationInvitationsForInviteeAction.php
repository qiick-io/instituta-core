<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\OrganisationInvitation;
use Illuminate\Support\Str;

/**
 * Drop pending invitations addressed to this email, optionally in one organisation.
 *
 * Used when the invitee is offboarded or deactivated so a leftover link cannot
 * restore membership without a fresh invite. Side effects: activity log, then hard-delete.
 */
final class RevokePendingOrganisationInvitationsForInviteeAction
{
    /**
     * @return int number of invitations revoked
     */
    public function execute(string $email, ?string $organisationId = null): int
    {
        $normalizedEmail = Str::lower(trim($email));

        $query = OrganisationInvitation::query()
            ->with('organisation')
            ->where('email', $normalizedEmail)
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
                        'reason' => 'invitee_offboarded',
                    ])
                    ->log('Organisation invitation revoked');
            }

            $invitation->delete();
            $revokedCount++;
        }

        return $revokedCount;
    }
}
