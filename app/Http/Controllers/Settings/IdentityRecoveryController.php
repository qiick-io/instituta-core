<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Requests\Settings\RecoveredPasskeyRegistrationRequest;
use App\Models\User;
use App\Services\StepUp\RecoveredFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\PublicKeyCredentialCreationOptions;

/** Recovery data stays in the enrollment response and out of Inertia history. */
final readonly class IdentityRecoveryController
{
    public function __construct(private RecoveredFactorService $recovery, private StepUpProductContract $product) {}

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $factors = $this->product->factors($request, $user);
        $canRestore = $this->recovery->isEligible($request, $user);

        $response = Inertia::render('settings/recover-passkey', [
            'canRestoreTotp' => $canRestore && Features::canManageTwoFactorAuthentication(),
            'canRestorePasskey' => $canRestore && Features::canManagePasskeys(),
            'canOpenSecurity' => ! $factors->isRecoveredSession && ($factors->hasPassword || $factors->hasTotp || $factors->passkeyIds !== []),
            'canReplacePasskey' => ! $factors->isRecoveredSession && Features::canManagePasskeys()
                && $factors->passkeyIds !== [] && ($factors->hasRecoveryCode || $factors->issuer !== null),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function beginTotp(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        abort_unless(Features::canManageTwoFactorAuthentication() && $this->recovery->isEligible($request, $this->user($request)), 403);
        $secret = $provider->generateSecretKey();
        $request->session()->put(RecoveredFactorService::TOTP_SETUP, Fortify::currentEncrypter()->encrypt($secret));

        return response()->json(['secret_key' => $secret])->header('Cache-Control', 'no-store');
    }

    public function completeTotp(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        abort_unless(Features::canManageTwoFactorAuthentication(), 403);
        $user = $this->user($request);
        $codes = $this->recovery->complete($request, $user, StepUpMethodEnum::Totp, function (User $locked) use ($request, $provider): void {
            $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);
            $secret = $request->session()->get(RecoveredFactorService::TOTP_SETUP);
            if (! is_string($secret) || ! $provider->verify(Fortify::currentEncrypter()->decrypt($secret), $request->string('code')->toString())) {
                throw ValidationException::withMessages(['code' => __('The provided two factor authentication code was invalid.')]);
            }

            $locked->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
            // Preserve the TOTP change for the after-commit listener across the recovery-code save.
            TwoFactorAuthenticationEnabled::dispatch(clone $locked);
        });

        return $this->restored($codes);
    }

    public function beginPasskey(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $user = $this->user($request);
        abort_unless(Features::canManagePasskeys() && $this->recovery->isEligible($request, $user), 403);
        $options = $generate($user);
        $request->session()->put(RecoveredFactorService::PASSKEY_SETUP, WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)])->header('Cache-Control', 'no-store');
    }

    public function completePasskey(RecoveredPasskeyRegistrationRequest $request, StorePasskey $store): JsonResponse
    {
        $codes = $this->recovery->complete($request, $this->user($request), StepUpMethodEnum::Passkey, function (User $locked) use ($request, $store): void {
            $options = $request->session()->pull(RecoveredFactorService::PASSKEY_SETUP);
            if (! is_string($options)) {
                throw ValidationException::withMessages(['credential' => __('Passkey registration session expired. Please try again.')]);
            }

            $store($locked, $request->string('name')->toString(), $request->credential(), WebAuthn::fromJson($options, PublicKeyCredentialCreationOptions::class));
        });

        return $this->restored($codes);
    }

    private function user(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $this->product->allowsBrowserSession($request)
            && $request->bearerToken() === null && ! $request->headers->has('X-Api-Key'), 403);

        return $user;
    }

    /** @param list<string> $codes */
    private function restored(array $codes): JsonResponse
    {
        return response()->json(['recovery_codes' => $codes])->header('Cache-Control', 'no-store');
    }
}
