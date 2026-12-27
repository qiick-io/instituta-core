<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Models\User;
use App\Services\StepUp\RecoveredFactorService;
use App\Services\StepUp\StepUpFactorsService;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;

/** Preserves the Fortify sign-in responder while sharing atomic factor claims with step-up. */
final class TwoFactorSignInController extends TwoFactorAuthenticatedSessionController
{
    public function store(TwoFactorLoginRequest $request): mixed
    {
        $user = $request->challengedUser();
        abort_unless($user instanceof User, 403);
        $stepUp = app(StepUpService::class);
        $recoveryCode = $request->input('recovery_code');
        $code = $request->input('code');
        $recoveryVersion = is_string($recoveryCode) ? app(RecoveredFactorService::class)->claimSignIn($request, $user, $recoveryCode) : null;
        $recovered = $recoveryVersion !== null;

        if (! $recovered && (! is_string($code) || ! $stepUp->verifySignInTotp($request, $user, $code))) {
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        $request->session()->forget('login.id');
        event(new ValidTwoFactorAuthenticationCodeProvided($user));
        $this->guard->login($user, ! $recovered && $request->remember());
        $userId = (string) $user->id;
        $stepUp->resetAuthenticator($userId, $recovered ? StepUpMethodEnum::RecoveryCode : StepUpMethodEnum::Totp);
        if ($request->session()->pull(StepUpFactorsService::VERIFIED_PASSWORD_USER) === $userId) {
            $stepUp->resetAuthenticator($userId, StepUpMethodEnum::Password);
        }

        $request->session()->regenerate();
        if ($recovered) {
            $request->session()->put(StepUpFactorsService::RECOVERED_SIGN_IN, $recoveryVersion);
            $request->session()->put('url.intended', route('identity-confirmation.recover-passkey', absolute: false));
        } else {
            $request->session()->forget(StepUpFactorsService::RECOVERED_SIGN_IN);
        }

        return app(TwoFactorLoginResponse::class);
    }
}
