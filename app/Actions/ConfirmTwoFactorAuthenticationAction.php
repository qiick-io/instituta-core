<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebPushEndReasonEnum;
use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\StepUp\SessionConfirmationRevocationService;
use App\Services\StepUp\TwoFactorSetupConfirmationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Fortify verifies the code against the instance the request loaded and saves that instance. An
 * enrollment replaced or cleared since then would be confirmed with a secret the account no
 * longer has: the row is locked and reloaded first.
 */
final class ConfirmTwoFactorAuthenticationAction extends ConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  int|float|string  $code
     */
    public function __invoke($user, #[\SensitiveParameter] $code): void
    {
        // Fortify accepts numeric JSON codes as well as strings from the settings form.
        if (is_int($code) || is_float($code)) {
            $code = (string) $code;
        }

        DB::transaction(function () use ($user, $code): void {
            if ($user instanceof User) {
                app(SessionConfirmationRevocationService::class)->lockAccount((string) $user->id);
                // A locking read returns the committed row. A plain one may answer from the snapshot an earlier
                // read of this transaction fixed, and that is where the proof's factor check runs.
                $user->refreshForUpdate();
            }

            if ($user instanceof User && $user->hasEnabledTwoFactorAuthentication() && request()->routeIs('two-factor.confirm')) {
                $this->confirmReplacement($user, $code);
            } else {
                parent::__invoke($user, $code);
            }

            if ($user instanceof User) {
                $userId = (string) $user->id;
                $stepUp = app(StepUpService::class);
                $request = request();
                // Fortify's enrollment check uses a separate replay store. Claim this code in
                // the shared sign-in and step-up store before making the new factor visible.
                app(SessionConfirmationRevocationService::class)->afterProofWrite(
                    static fn () => $stepUp->verifySignInTotp($request, $user, $code),
                );
                DB::afterCommit(static fn () => $stepUp->resetAuthenticator($userId, StepUpMethodEnum::Totp));
            }
        });
    }

    private function confirmReplacement(User $user, #[\SensitiveParameter] mixed $code): void
    {
        $request = request();
        $setup = app(TwoFactorSetupConfirmationService::class);
        $secret = $setup->replacementSecret($request, $user);
        if ($secret === null) {
            throw ValidationException::withMessages(['code' => __('Start authenticator replacement again.')])
                ->errorBag('confirmTwoFactorAuthentication');
        }

        // Fortify verifies the pending seed before it saves any changes.
        $candidate = (clone $user)->forceFill(['two_factor_secret' => $secret]);
        parent::__invoke($candidate, $code);
        app(GenerateNewRecoveryCodes::class)($candidate);
        app(EndWebPushSubscriptionsAction::class)->execute($candidate, WebPushEndReasonEnum::FactorReset);
        app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($candidate, $request->session()->getId());
        app(ActivityEventLoggerService::class)->twoFactorReplaced($candidate);
        $user->setRawAttributes($candidate->getAttributes(), sync: true);

        $version = $candidate->browser_session_version;
        DB::afterCommit(static function () use ($request, $setup, $user, $version): void {
            $request->session()->put(EnsureActiveBrowserSessionMiddleware::VERSION, $version);
            app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, RevocationReasonEnum::TwoFactorReset, actor: $user);
            rescue(static fn () => $setup->forget($request, $user));
        });
    }
}
