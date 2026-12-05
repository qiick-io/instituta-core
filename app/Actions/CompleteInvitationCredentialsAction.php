<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Set the invitee's password then consume the invitation (roles + perimeter).
 *
 * The password is written inside the accept transaction so a revoked or expired invitation
 * cannot leave a credentialed, memberless account. Passkey enrollment uses Fortify's
 * registration routes while the enrollment session is active, then calls
 * {@see AcceptOrganisationInvitationAction::execute()} separately.
 */
final class CompleteInvitationCredentialsAction
{
    public function __construct(
        private readonly AcceptOrganisationInvitationAction $acceptOrganisationInvitation,
    ) {}

    public function withPassword(string $plainToken, User $user, string $password): void
    {
        if ($user->password !== null && $user->password !== '') {
            throw ValidationException::withMessages([
                'password' => __('A password is already set for this account.'),
            ]);
        }

        $this->acceptOrganisationInvitation->execute($plainToken, $user, password: $password);
    }

    public function afterPasskey(string $plainToken, User $user): void
    {
        if ($user->passkeys()->count() < 1) {
            throw ValidationException::withMessages([
                'invitation' => __('Register a passkey before continuing.'),
            ]);
        }

        $this->acceptOrganisationInvitation->execute($plainToken, $user);
    }
}
