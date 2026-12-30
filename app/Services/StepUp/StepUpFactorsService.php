<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Data\StepUpFactorsData;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Reads the live account and adapts Fortify's authenticators to shared confirmation. */
final readonly class StepUpFactorsService
{
    public const string RECOVERED_SIGN_IN = 'identity_confirmation.recovered';

    public const string VERIFIED_PASSWORD_USER = 'identity_confirmation.verified_password_user';

    public function __construct(
        private GenerateVerificationOptions $options,
        private VerifyPasskey $passkey,
    ) {}

    public function read(Request $request, User $user): StepUpFactorsData
    {
        $live = $user->newQuery()->useWritePdo()->findOrFail($user->id);
        $passkeyIds = array_values($live->passkeys()->useWritePdo()->orderBy('credential_id')->pluck('credential_id')
            ->map(fn (mixed $id): string => (string) $id)->all());
        $recoveryGeneration = DB::table('user_recovery_code_generations')->useWritePdo()->where('user_id', $live->id)->value('generation');
        // Any change to the email, password, authenticators or the recovery-code batch ends earlier confirmations.
        $version = hash_hmac('sha256', serialize([
            $live->email, $live->password, $live->two_factor_secret,
            $live->two_factor_confirmed_at?->getTimestamp(), $recoveryGeneration, $passkeyIds,
        ]), Crypt::getKey());

        return new StepUpFactorsData(
            credentialVersion: $version,
            hasPassword: $live->password !== null,
            hasTotp: $live->hasEnabledTwoFactorAuthentication(),
            passkeyIds: $passkeyIds,
            webauthnHandle: rtrim(strtr(base64_encode($live->getPasskeyUserHandle()), '+/', '-_'), '='),
            hasRecoveryCode: $live->two_factor_recovery_codes !== null && $live->recoveryCodes() !== [],
            isRecoveredSession: $request->hasSession() && (bool) $request->session()->get(self::RECOVERED_SIGN_IN),
            totpGeneration: $live->two_factor_secret === null ? null : hash_hmac('sha256', $live->two_factor_secret, Crypt::getKey()),
        );
    }

    /** Verify against the same Fortify window, returning the exclusive end of the last matching step. */
    public function totpReplayUntil(User $user, #[\SensitiveParameter] string $code): ?int
    {
        $secret = $user->two_factor_secret;
        if ($secret === null || preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
            return null;
        }

        $engine = new Google2FA;
        $window = (int) config('fortify-options.two-factor-authentication.window', $engine->getWindow());
        $seconds = $engine->getKeyRegeneration();
        $step = intdiv(Date::now()->getTimestamp(), $seconds);
        $decrypted = Fortify::currentEncrypter()->decrypt($secret);

        for ($candidate = $step + $window; $candidate >= $step - $window; $candidate--) {
            if ($engine->verifyKey($decrypted, $code, 0, $candidate)) {
                return ($candidate + $window + 1) * $seconds;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function options(User $user): array
    {
        return WebAuthn::toBrowserArray(($this->options)($user));
    }

    /**
     * @param  array<array-key, mixed>  $assertion
     * @param  array<string, mixed>  $options
     */
    public function verifyPasskey(User $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        try {
            $credential = WebAuthn::fromJson(json_encode($assertion, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $challenge = WebAuthn::fromJson(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class);
            ($this->passkey)($credential, $challenge, $user);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
