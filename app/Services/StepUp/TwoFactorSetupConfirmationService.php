<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\StepUp\StepUpService;

/**
 * Lets the confirmation that starts authenticator enrollment also cover the QR, the setup key
 * and the code that confirms it. Each of those routes used to consume its own single-use proof,
 * so a password-only account typed the password four times and a slow code then expired.
 */
final readonly class TwoFactorSetupConfirmationService
{
    private const string PREFIX = 'two_factor_setup_confirmation:';

    public function __construct(private StepUpFactorsService $factors) {}

    /** The setup reads and the confirm write that follow a confirmed enable. */
    public function covers(Request $request, User $user): bool
    {
        return $this->coveredEnrollment($request, $user) !== null;
    }

    /** @return array{secret: ?string}|null */
    public function coveredEnrollment(Request $request, User $user): ?array
    {
        if (! $request->routeIs('two-factor.qr-code', 'two-factor.secret-key', 'two-factor.confirm')) {
            return null;
        }

        return $this->cover($request, $user);
    }

    public function replacementSecret(Request $request, User $user): ?string
    {
        return $this->coveredEnrollment($request, $user)['secret'] ?? null;
    }

    public function forget(Request $request, User $user): void
    {
        Cache::forget($this->key($request, $user));
    }

    /** @return array{secret: ?string}|null */
    private function cover(Request $request, User $user): ?array
    {
        $cover = Cache::get($this->key($request, $user));
        if (! is_array($cover) || ! is_int($cover['expires'] ?? null) || ! is_string($cover['version'] ?? null)
            || $cover['expires'] <= now()->getTimestamp()) {
            return null;
        }

        $factors = $this->factors->read($request, $user);
        $secret = $cover['secret'] ?? null;
        if ($factors->isRecoveredSession || $factors->totpGeneration === null || $cover['version'] !== $factors->credentialVersion
            || $factors->hasTotp !== is_string($secret)) {
            return null;
        }

        return ['secret' => is_string($secret) ? $secret : null];
    }

    /**
     * Prepare the replacement without changing the registered factor.
     *
     * @return array{version: string, secret: string}|null
     */
    public function prepareReplacement(Request $request, User $user): ?array
    {
        if (! $request->routeIs('two-factor.enable') || ! $request->boolean('force')) {
            return null;
        }

        $factors = $this->factors->read($request, $user);
        if (! $factors->hasTotp) {
            return null;
        }

        $length = (int) config('fortify-options.two-factor-authentication.secret-length', 16);
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey($length);

        return ['version' => $factors->credentialVersion, 'secret' => Fortify::currentEncrypter()->encrypt($secret)];
    }

    /** @return array{version: string, secret: null}|null */
    public function pendingEnrollment(Request $request, User $user): ?array
    {
        $factors = $this->factors->read($request, $user);

        return $factors->hasTotp || $factors->isRecoveredSession || $factors->totpGeneration === null
            ? null : ['version' => $factors->credentialVersion, 'secret' => null];
    }

    /**
     * Publish only the pending enrollment that the committed request saw.
     *
     * @param  array{version: string, secret: ?string}  $enrollment
     */
    public function publish(Request $request, User $user, StepUpConfirmationData $confirmation, array $enrollment): void
    {
        $expires = $confirmation->verifiedAt + StepUpService::FRESHNESS;
        $secondsLeft = $expires - now()->getTimestamp();
        if ($secondsLeft > 0) {
            Cache::put($this->key($request, $user), [...$enrollment, 'expires' => $expires], $secondsLeft);
        }
    }

    /** Person and browser: another session of the same account cannot reuse the cover. */
    private function key(Request $request, User $user): string
    {
        return self::PREFIX.hash_hmac('sha256', $user->id.'|'.$request->session()->getId(), Crypt::getKey());
    }
}
