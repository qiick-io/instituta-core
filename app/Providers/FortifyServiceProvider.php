<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Responses\ClearHistoryLogoutResponse;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse as SuccessfulPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Qiick\Access\Passwords\PasswordSignInTimeboxService;
use Symfony\Component\HttpFoundation\Response;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LogoutResponse::class, ClearHistoryLogoutResponse::class);

        // One answer for a known, an unknown and a repeated email, so the forms do not reveal accounts.
        foreach ([SuccessfulPasswordResetLinkRequestResponseContract::class, FailedPasswordResetLinkRequestResponseContract::class] as $contract) {
            $this->app->bind($contract, fn (): SuccessfulPasswordResetLinkRequestResponse => new SuccessfulPasswordResetLinkRequestResponse(
                'If an account exists for this address, we have emailed a password reset link.',
            ));
        }

        $this->app->bind(FailedPasswordResetResponseContract::class, fn (): FailedPasswordResetResponse => new FailedPasswordResetResponse(PasswordBroker::INVALID_TOKEN));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::provider('password-recovery', static fn ($app, array $config): PasswordRecoveryUserProvider => new PasswordRecoveryUserProvider($app['hash'], $config['model']));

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
        Fortify::authenticateUsing(fn (Request $request): ?User => app(PasswordSignInTimeboxService::class)
            ->authenticate(fn (): ?User => $this->authenticatePassword($request)));

        Passkeys::authorizeLoginUsing(
            fn (Request $request, PasskeyUser $user): bool => $user instanceof User && $user->is_active,
        );
    }

    /**
     * Verify the password and rehash it only while the verified credential is still current.
     */
    private function authenticatePassword(Request $request): ?User
    {
        $user = User::query()->where('email', $request->input(Fortify::username()))->first();
        $password = (string) $request->input('password');

        if ($user === null || ! $user->is_active || $user->password === null || ! Hash::check($password, $user->password)) {
            return null;
        }

        // Fortify only rehashes on its default path. A concurrent password reset
        // or deactivation wins over this rehash and the sign-in fails.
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

        // Login listeners see the original HTTP request, not the resolved Fortify FormRequest.
        app(Request::class)->attributes->set(StepUpFactorsService::VERIFIED_PASSWORD_USER, (string) $user->id);

        return $user;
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

        // The page renders the shared confirmation form, which asks the server for the eligible methods.
        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/confirm-password', [
            'context' => $request->session()->get(RequireIdentityConfirmationMiddleware::DOWNLOAD_CONTEXT.'.reference', 'recent'),
            'canRecoverAccount' => Features::enabled(Features::resetPasswords())
                && in_array($request->session()->get('url.intended'), [route('security.edit'), route('security.edit', absolute: false)], true),
        ]));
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

        // Per client address; the password broker limits each account. A refused request gets the answer
        // of every other one, with `Retry-After`, and sends nothing.
        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(5)->by((string) $request->ip())
            ->response(fn (Request $request, array $headers): Response => tap(
                app(SuccessfulPasswordResetLinkRequestResponseContract::class)->toResponse($request),
                fn (Response $response) => $response->headers->add($headers),
            )));

        // Fortify has no limiter setting for this route.
        $this->app->booted(fn () => Route::getRoutes()->getByName('password.email')?->middleware('throttle:password-reset'));

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
