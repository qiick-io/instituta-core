<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Activity;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Support\Str;

/** Remove invitations the user accepted, including those received before an email change. */
final class EraseUserInvitationsAction
{
    public function execute(User $user, ?string $originalEmail = null): int
    {
        $acceptedIds = Activity::query()->where('causer_type', User::class)->where('causer_id', $user->id)
            ->where('event', 'organisation_invitation_accepted')->get(['properties'])->pluck('properties.public_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));

        $invitations = OrganisationInvitation::query()->whereIn('public_id', $acceptedIds);
        if ($originalEmail !== null) {
            app(ForgetAdminChangeDetailsAction::class)->forgetEmail($originalEmail);
            $invitations->orWhere('email', $originalEmail);
        }

        return $invitations->delete();
    }
}
