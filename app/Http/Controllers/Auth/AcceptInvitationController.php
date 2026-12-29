<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\AcceptOrganisationInvitationAction;
use App\Actions\CompleteInvitationCredentialsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreInvitationPasswordRequest;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Guest and authenticated accept page for an organisation invitation token.
 *
 * Maps server state onto InvitationFlow props: unavailable, sign-in, accept, or credentials.
 * Invalid and already-used tokens share the unavailable state so the page is not an oracle
 * for which invitations exist. Only invitation shells with no organisation membership are
 * resumed without a normal sign-in; existing accounts (including passwordless SSO) must
 * authenticate first.
 */
final class AcceptInvitationController extends Controller
{
    public const string ENROLLMENT_SESSION_KEY = 'invitation.enrollment_token';

    public function show(Request $request, string $token): Response
    {
        $invitation = OrganisationInvitation::findByPlainToken($token);

        if ($invitation === null || $invitation->accepted_at !== null || $invitation->isExpired()) {
            return Inertia::render('auth/accept-invitation', [
                'invitation' => ['state' => 'unavailable'],
            ]);
        }

        $roleConflict = $invitation->roleConflictMessage();

        if ($roleConflict !== null) {
            return Inertia::render('auth/accept-invitation', [
                'invitation' => ['state' => 'unavailable', 'message' => $roleConflict],
            ]);
        }

        $invitation->loadMissing('organisation:id,name');
        $organisationName = $invitation->organisation->name ?? __('Organisation');
        $existingUser = User::query()->where('email', $invitation->email)->first();
        $user = $request->user();

        if ($user instanceof User && $this->isEnrollmentUser($user, $invitation)) {
            return Inertia::render('auth/accept-invitation', [
                'invitation' => [
                    'state' => 'credentials',
                    'passwordHref' => route('invitations.password', ['token' => $token]),
                    'passkeyHref' => route('invitations.passkey', ['token' => $token]),
                    'email' => $invitation->email,
                ],
            ]);
        }

        if (($existingUser === null || $this->isResumableInvitationShell($existingUser)) && $user === null) {
            return Inertia::render('auth/accept-invitation', [
                'invitation' => [
                    'state' => 'accept',
                    'acceptHref' => route('invitations.accept.store', ['token' => $token]),
                    'organisationName' => $organisationName,
                ],
            ]);
        }

        if ($user === null || Str::lower((string) $user->email) !== Str::lower($invitation->email)) {
            $request->session()->put('url.intended', $request->fullUrl());

            return Inertia::render('auth/accept-invitation', [
                'invitation' => [
                    'state' => 'sign-in',
                    'signInHref' => route('login'),
                    'email' => $invitation->email,
                ],
            ]);
        }

        return Inertia::render('auth/accept-invitation', [
            'invitation' => [
                'state' => 'accept',
                'acceptHref' => route('invitations.accept.store', ['token' => $token]),
                'organisationName' => $organisationName,
            ],
        ]);
    }

    public function store(
        Request $request,
        string $token,
        AcceptOrganisationInvitationAction $acceptOrganisationInvitationAction,
    ): RedirectResponse {
        $invitation = OrganisationInvitation::findByPlainToken($token);

        if ($invitation === null || $invitation->accepted_at !== null || $invitation->isExpired()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation is no longer available.'),
            ]);
        }

        $roleConflict = $invitation->roleConflictMessage();

        if ($roleConflict !== null) {
            throw ValidationException::withMessages(['invitation' => $roleConflict]);
        }

        $existingUser = User::query()->where('email', $invitation->email)->first();
        $user = $request->user();

        if ($user === null) {
            if ($existingUser === null) {
                $invitee = $acceptOrganisationInvitationAction->provisionInvitee($token);
                Auth::login($invitee);
                $request->session()->regenerate();
                $request->session()->put(self::ENROLLMENT_SESSION_KEY, $token);

                return to_route('invitations.accept', ['token' => $token]);
            }

            if ($this->isResumableInvitationShell($existingUser)) {
                Auth::login($existingUser);
                $request->session()->regenerate();
                $request->session()->put(self::ENROLLMENT_SESSION_KEY, $token);

                return to_route('invitations.accept', ['token' => $token]);
            }

            $request->session()->put('url.intended', route('invitations.accept', ['token' => $token]));

            return redirect()->route('login');
        }

        if ($this->isEnrollmentUser($user, $invitation)) {
            return to_route('invitations.accept', ['token' => $token]);
        }

        $acceptOrganisationInvitationAction->execute($token, $user);

        $request->session()->forget(self::ENROLLMENT_SESSION_KEY);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('You joined the organisation.')]);

        return to_route('dashboard');
    }

    public function storePassword(
        StoreInvitationPasswordRequest $request,
        string $token,
        CompleteInvitationCredentialsAction $completeInvitationCredentialsAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        $completeInvitationCredentialsAction->withPassword(
            $token,
            $user,
            (string) $request->validated('password'),
        );

        $request->session()->forget(self::ENROLLMENT_SESSION_KEY);
        $request->session()->regenerate();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('You joined the organisation.')]);

        return to_route('dashboard');
    }

    public function showPasskey(Request $request, string $token): Response|RedirectResponse
    {
        $invitation = OrganisationInvitation::findByPlainToken($token);
        $user = $request->user();

        if ($invitation === null
            || $invitation->accepted_at !== null
            || $invitation->isExpired()
            || $invitation->roleConflictMessage() !== null
            || ! $user instanceof User
            || ! $this->isEnrollmentUser($user, $invitation)
        ) {
            return to_route('invitations.accept', ['token' => $token]);
        }

        return Inertia::render('auth/invitation-passkey', [
            'email' => $invitation->email,
            'completeHref' => route('invitations.passkey.store', ['token' => $token]),
            'backHref' => route('invitations.accept', ['token' => $token]),
        ]);
    }

    public function storePasskey(
        Request $request,
        string $token,
        CompleteInvitationCredentialsAction $completeInvitationCredentialsAction,
    ): RedirectResponse {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        $completeInvitationCredentialsAction->afterPasskey($token, $user);

        $request->session()->forget(self::ENROLLMENT_SESSION_KEY);
        $request->session()->regenerate();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('You joined the organisation.')]);

        return to_route('dashboard');
    }

    /**
     * A shell invitee account with no password and no passkey still needs credentials.
     */
    private function isEnrollmentUser(User $user, OrganisationInvitation $invitation): bool
    {
        if (Str::lower((string) $user->email) !== Str::lower($invitation->email)) {
            return false;
        }

        return $this->isResumableInvitationShell($user) && $invitation->accepted_at === null;
    }

    /**
     * Resume only invitation-created shells: no credentials and no organisation membership.
     * Passwordless SSO members of another organisation must sign in normally.
     */
    private function isResumableInvitationShell(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $hasPassword = $user->password !== null && $user->password !== '';
        $hasPasskey = $user->passkeys()->exists();

        if ($hasPassword || $hasPasskey) {
            return false;
        }

        return ! Principal::query()->where('user_id', $user->getKey())->exists();
    }
}
