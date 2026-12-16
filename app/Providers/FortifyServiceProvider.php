<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Refuse inactive users on every local login path (password, two-factor and passkey).
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()->where('email', $request->input(Fortify::username()))->first();

            $password = (string) $request->input('password');

            if ($user === null || ! $user->is_active || $user->password === null || ! Hash::check($password, $user->password)) {
                return null;
            }

            // Fortify rehashes only on its default path, so a custom callback has to move a
            // legacy bcrypt hash to Argon2id itself. This runs before any TOTP challenge; it
            // rewrites the same password, and only over the hash just verified on a still active
            // account, so a reset or change committed meanwhile wins and this sign-in fails.
            if (config('hashing.rehash_on_login', true) && Hash::needsRehash($user->password)) {
                $rehash = Hash::make($password);
                $isRehashed = User::query()->whereKey($user->getKey())
                    ->where('password', $user->password)
                    ->where('is_active', true)
                    ->update(['password' => $rehash]) === 1;

                if (! $isRehashed) {
                    return null;
                }

                $user->setRawAttributes(['password' => $rehash] + $user->getAttributes(), true);
            }

            return $user;
        });

        Passkeys::authorizeLoginUsing(
            fn (Request $request, PasskeyUser $user): bool => $user instanceof User && $user->is_active,
        );
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            return Inertia::render('auth/login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'canManagePasskeys' => Features::canManagePasskeys(),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(function (Request $request) {
            $canManagePasskeys = Features::canManagePasskeys();
            $user = auth()->user();

            return Inertia::render('auth/confirm-password', [
                'canRecoverAccount' => Features::enabled(Features::resetPasswords())
                    && $request->session()->get('url.intended') === route('security.edit'),
                'canManagePasskeys' => $canManagePasskeys,
                'hasPasskeys' => $canManagePasskeys
                    && $user !== null
                    && $user->hasPasskeysEnabled(),
            ]);
        });
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(app(SettingsRepositoryService::class)->loginMaxAttempts())->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
