<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Activity;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Removes invitations the user accepted, including those received before an email change.
 * A verified address also links pending invitations and prepared admin decisions to the user.
 */
final class EraseUserInvitationsAction
{
    public function execute(User $user, #[\SensitiveParameter] ?string $verifiedEmail = null): int
    {
        $acceptedIds = Activity::query()->where('causer_type', User::class)->where('causer_id', $user->id)
            ->where('event', 'organisation_invitation_accepted')->get(['properties'])->pluck('properties.public_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));

        $invitations = OrganisationInvitation::query()->whereIn('public_id', $acceptedIds);
        if ($verifiedEmail !== null) {
            app(ForgetAdminChangeDetailsAction::class)->forgetEmail($verifiedEmail);
            $invitations->orWhere('email', $verifiedEmail);
        }

        return $invitations->delete();
    }
}
