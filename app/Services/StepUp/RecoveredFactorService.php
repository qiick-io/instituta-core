<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Actions\ConsumeSavedRecoveryCodeAction;
use App\Actions\EndWebPushSubscriptionsAction;
use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Actions\RevokeMcpOAuthAfterAccountChangeAction;
use App\Enums\WebPushEndReasonEnum;
use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Allows a recovery-code sign-in to restore one factor against the credential state it recovered. */
final readonly class RecoveredFactorService
{
    public const string TOTP_SETUP = 'identity_confirmation.recovery_totp';

    public const string PASSKEY_SETUP = 'identity_confirmation.recovery_passkey';

    public function __construct(private StepUpProductContract $product) {}

    public function claimSignIn(Request $request, User $user, #[\SensitiveParameter] string $code): ?string
    {
        return $user->getConnection()->transaction(function () use ($request, $user, $code): ?string {
            $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->id);

            if (! app(ConsumeSavedRecoveryCodeAction::class)->execute($locked, $code)) {
                return null;
            }
            // Someone else may have used the account and registered their own phone.
            app(EndWebPushSubscriptionsAction::class)->execute($locked, WebPushEndReasonEnum::Recovered);

            return $this->product->factors($request, $locked)->credentialVersion;
        });
    }

    public function isEligible(Request $request, User $user): bool
    {
        $guard = Auth::guard('web');
        $version = $request->session()->get(StepUpFactorsService::RECOVERED_SIGN_IN);

        return is_string($version)
            && $user->is_active
            && (string) $request->session()->get($guard->getName()) === (string) $user->id
            && $this->product->allowsBrowserSession($request)
            && $request->bearerToken() === null
            && ! $request->headers->has('X-Api-Key')
            && hash_equals($version, $this->product->factors($request, $user)->credentialVersion);
    }

    /**
     * Serialize restoration against other recovered browsers and rotate the saved codes in the same commit.
     *
     * @param  Closure(User): void  $enroll
     * @return list<string>
     */
    public function complete(Request $request, User $user, StepUpMethodEnum $method, Closure $enroll): array
    {
        abort_unless($this->isEligible($request, $user), 403);
        $restoration = $user->getConnection()->transaction(function () use ($request, $user, $method, $enroll): array {
            // Keep the lock order used by confirmation and session revocation.
            app(SessionConfirmationRevocationService::class)->lockAccount((string) $user->id);
            app(ForgetIdempotencyKeysAction::class)->forAccountRecovery($user, $user);
            if ($method === StepUpMethodEnum::Totp) {
                app(StepUpService::class)->resetAuthenticator((string) $user->id, $method);
            }

            $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            abort_unless($this->isEligible($request, $locked), 403);
            $enroll($locked);
            app(GenerateNewRecoveryCodes::class)($locked);
            app(EndWebPushSubscriptionsAction::class)->execute($locked, WebPushEndReasonEnum::Recovered);
            app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($locked, $request->session()->getId());
            $this->product->audit($request, 'recovery.factor_restored', $method);

            return ['codes' => array_values($locked->recoveryCodes()), 'browser_session_version' => $locked->browser_session_version];
        });

        // A recovered account may have been used by someone else: retire its connected apps, as a factor reset does.
        app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, RevocationReasonEnum::TwoFactorReset, actor: $user);
        $request->session()->forget([StepUpFactorsService::RECOVERED_SIGN_IN, self::TOTP_SETUP, self::PASSKEY_SETUP]);
        $request->session()->regenerate(true);
        $user->refresh();
        $request->session()->put(EnsureActiveBrowserSessionMiddleware::VERSION, $restoration['browser_session_version']);

        return $restoration['codes'];
    }
}
