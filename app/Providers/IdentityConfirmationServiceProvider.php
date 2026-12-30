<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\ConfirmTwoFactorAuthenticationAction;
use App\Actions\DeletePasskeyAction;
use App\Actions\EndWebPushSubscriptionsAction;
use App\Actions\NotifyAccountConfirmationChangedAction;
use App\Enums\WebPushEndReasonEnum;
use App\Http\Controllers\Settings\SavedRecoveryCodesController;
use App\Http\Controllers\Settings\TwoFactorSignInController;
use App\Http\Middleware\ConfirmLegacyIdentityMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\User;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\StepUp\SessionConfirmationRevocationService;
use App\Services\StepUp\StepUpActionService;
use App\Services\StepUp\StepUpFactorsService;
use App\Services\WebPush\WebPushService;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\RecoveryCode;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/** Secures the named Fortify and product routes without replacing their domain actions. */
final class IdentityConfirmationServiceProvider extends ServiceProvider
{
    private const int SENSITIVE_ACTIONS_PER_MINUTE = 6;

    public function register(): void
    {
        $this->app->scoped(StepUpProductContract::class, InstitutaStepUpService::class);
        $this->app->scoped(SessionConfirmationRevocationService::class);
        $this->app->bind(DeletePasskey::class, DeletePasskeyAction::class);
        $this->app->bind(ConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthenticationAction::class);
        $this->app->bind(TwoFactorAuthenticatedSessionController::class, TwoFactorSignInController::class);
        $this->app->bind(RecoveryCodeController::class, SavedRecoveryCodesController::class);
    }

    public function boot(): void
    {
        // The confirmation challenge is not an attempt: only the request that reaches the action counts.
        RateLimiter::for('sensitive-action', static fn (Request $request): Limit => Limit::perMinute(self::SENSITIVE_ACTIONS_PER_MINUTE)
            ->by($request->route()?->getName().'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->after(static fn (Response $response): bool => $response->getStatusCode() !== Response::HTTP_LOCKED));

        $this->app->booted(function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            // These writes need a verified address to receive the factor-change notice.
            foreach (['passkey.store', 'two-factor.enable', 'two-factor.confirm'] as $name) {
                $routes->getByName($name)?->middleware('verified');
            }

            foreach (StepUpActionService::RECENT as $name) {
                $routes->getByName($name)?->middleware(RequireRecentIdentityMiddleware::class);
            }
            foreach (StepUpActionService::RECENT_LESSONS as $name) {
                $routes->getByName($name)?->middleware(RequireRecentIdentityMiddleware::class.':lesson');
            }

            foreach (StepUpActionService::PROTECTED as $name) {
                $routes->getByName($name)?->middleware(RequireIdentityConfirmationMiddleware::class);
            }

            foreach (['password.confirm.store', 'passkey.confirm-options', 'passkey.confirm'] as $name) {
                $routes->getByName($name)?->middleware(ConfirmLegacyIdentityMiddleware::class);
            }
        });

        Event::listen(RecoveryCodesGenerated::class, static function (RecoveryCodesGenerated $event): void {
            DB::table('user_recovery_code_generations')->upsert(
                ['user_id' => $event->user->getAuthIdentifier(), 'generation' => (string) Str::uuid()],
                ['user_id'],
                ['generation'],
            );
        });

        Event::listen(PasskeyRegistered::class, static function (PasskeyRegistered $event): void {
            $user = $event->user;
            if (! $user instanceof User) {
                return;
            }

            $request = app(Request::class);
            if ($request->routeIs('identity-confirmation.complete-recovered-passkey')) {
                return; // The enrollment rotates the full batch before it commits.
            }
            // The account's row lock, as the cleanup of an abandoned authenticator setup takes it: the codes
            // are read after a cleanup that ran first, and one that runs later sees this passkey.
            DB::transaction(static function () use ($user, $request): void {
                $codes = User::query()->whereKey($user->id)->lockForUpdate()->first()?->recoveryCodes() ?? [];
                if ($request->attributes->get(RequireIdentityConfirmationMiddleware::CONFIRMED_METHOD) === StepUpMethodEnum::RecoveryCode) {
                    $codes[] = RecoveryCode::generate();
                    $user->forceFill([
                        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
                    ])->save();
                } elseif ($codes === []) {
                    app(GenerateNewRecoveryCodes::class)($user);
                }
            });
        });

        Event::listen(PasskeyVerified::class, static function (PasskeyVerified $event): void {
            $request = app(Request::class);
            if ($request->routeIs('passkey.login')) {
                $request->attributes->set('identity_confirmation.sign_in_passkey', $event->passkey->credential_id);
            }
        });

        Event::listen(TwoFactorAuthenticationChallenged::class, static function (TwoFactorAuthenticationChallenged $event): void {
            $request = app(Request::class);
            if ($request->routeIs('login.store')) {
                $userId = (string) $event->user->id;
                $hasVerifiedPassword = $request->attributes->get(StepUpFactorsService::VERIFIED_PASSWORD_USER) === $userId;
                $request->session()->put(StepUpFactorsService::VERIFIED_PASSWORD_USER, $hasVerifiedPassword ? $userId : null);
            }
        });

        Event::listen(Login::class, static function (Login $event): void {
            if ($event->guard !== 'web' || ! $event->user instanceof User) {
                return;
            }

            $request = app(Request::class);
            $userId = (string) $event->user->id;
            $passkey = $request->attributes->get('identity_confirmation.sign_in_passkey');
            if (is_string($passkey) && $request->routeIs('passkey.login')) {
                app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Passkey, $passkey);
            } elseif ($request->routeIs('login.store') && $request->attributes->get(StepUpFactorsService::VERIFIED_PASSWORD_USER) === $userId) {
                app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Password);
            }
        });

        Event::listen(
            [PasskeyRegistered::class, PasskeyDeleted::class, TwoFactorAuthenticationConfirmed::class, TwoFactorAuthenticationDisabled::class, RecoveryCodesGenerated::class],
            static function (object $event): void {
                if (isset($event->user) && $event->user instanceof User
                    && ! ($event instanceof PasskeyRegistered && app(Request::class)->routeIs('identity-confirmation.complete-recovered-passkey'))) {
                    app(NotifyAccountConfirmationChangedAction::class)->execute($event->user);
                }
            },
        );

        // A phone registered before the account's factors changed must be registered again.
        Event::listen(
            [PasskeyDeleted::class, PasskeyRegistered::class, TwoFactorAuthenticationDisabled::class, TwoFactorAuthenticationEnabled::class],
            static function (object $event): void {
                if (! isset($event->user) || ! $event->user instanceof User) {
                    return;
                }

                // Adding a first passkey or authenticator app resets nothing.
                $isReset = match (true) {
                    $event instanceof PasskeyRegistered => app(Request::class)->routeIs('passkey.store') && app(Request::class)->boolean('replace_lost_passkey'),
                    $event instanceof TwoFactorAuthenticationEnabled => ($event->user->getPrevious()['two_factor_secret'] ?? null) !== null,
                    default => true,
                };
                if ($isReset) {
                    app(EndWebPushSubscriptionsAction::class)->execute($event->user, WebPushEndReasonEnum::FactorReset);
                }

                // Fortify's in-place replacement keeps the confirmation timestamp of an enabled factor.
                if ($isReset && $event instanceof TwoFactorAuthenticationEnabled && $event->user->hasEnabledTwoFactorAuthentication()
                    && ! app(Request::class)->routeIs('identity-confirmation.complete-recovered-totp')) {
                    app(NotifyAccountConfirmationChangedAction::class)->execute($event->user);
                }
            },
        );

        // Signing out on a phone ends its notifications. A session that only timed out keeps them.
        Event::listen([Logout::class, CurrentDeviceLogout::class], static function (Logout|CurrentDeviceLogout $event): void {
            $request = app(Request::class);
            $phoneId = $request->hasSession() ? $request->session()->get(WebPushService::SESSION_KEY) : null;
            if ($event->guard === 'web' && $event->user instanceof User && is_string($phoneId)) {
                app(EndWebPushSubscriptionsAction::class)->execute($event->user, WebPushEndReasonEnum::SignedOut, $phoneId);
            }
        });

        Event::listen(TwoFactorAuthenticationDisabled::class, static function (TwoFactorAuthenticationDisabled $event): void {
            if ($event->user->passkeys()->exists()) {
                app(GenerateNewRecoveryCodes::class)($event->user);
            }
        });
    }
}
