<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Qiick\Access\Passwords\PasswordPolicyService;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $user
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at?->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $props['twoFactorEnabled'] = function () use ($request, $user): bool {
                // Deferred sidebar reloads must not clear an in-progress enrollment.
                $this->clearAbandonedEnrollment($request, $user);

                return $user->hasEnabledTwoFactorAuthentication();
            };
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Fortify's own cleanup (`ensureStateIsValid()`) disables two-factor authentication whenever
     * any of its columns is set. On an account with a passkey and no authenticator app that
     * replaced the saved recovery codes and revoked connected apps each time the page was read.
     * This keeps Fortify's timing and clears only an unconfirmed secret.
     */
    private function clearAbandonedEnrollment(TwoFactorAuthenticationRequest $request, User $user): void
    {
        $session = $request->session();
        $now = now()->getTimestamp();
        $isPending = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            $session->put('two_factor_empty_at', $now);
        }

        if (! $isPending) {
            $session->forget('two_factor_confirming_at');

            return;
        }

        // The first read with a pending secret starts the clock, as in Fortify: a later one ends it.
        if ($session->get('two_factor_confirming_at') === null) {
            $session->put('two_factor_confirming_at', $now);
        }

        if (! $session->hasOldInput('code') && $session->get('two_factor_confirming_at', 0) !== $now) {
            // Only the enrollment this request saw, and only while it is still unconfirmed: a code confirmed
            // or a new enrollment started since then is another one.
            $isCleared = User::query()->whereKey($user->id)->where('two_factor_secret', $user->getRawOriginal('two_factor_secret'))
                ->whereNull('two_factor_confirmed_at')->update(['two_factor_secret' => null]) === 1;
            if ($isCleared) {
                // Enabling replaced the recovery codes: a passkey still needs them, an account without one does not.
                User::query()->whereKey($user->id)->whereNull('two_factor_secret')->whereDoesntHave('passkeys')
                    ->update(['two_factor_recovery_codes' => null]);
            }
            $user->refresh();
            $session->forget('two_factor_confirming_at');
        }
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $user->update([
            'password' => app(PasswordPolicyService::class)->validatedHash((string) $request->string('password'), $user),
        ]);

        app(ActivityEventLoggerService::class)->settingsUpdated($user, ['password']);

        return back();
    }
}
