<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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
        if (! $request->routeIs('two-factor.qr-code', 'two-factor.secret-key', 'two-factor.confirm')) {
            return false;
        }

        $cover = Cache::get($this->key($request, $user));
        if (! is_array($cover) || ! is_int($cover['expires'] ?? null) || ! is_string($cover['version'] ?? null)
            || $cover['expires'] <= now()->getTimestamp()) {
            return false;
        }

        return $cover['version'] === $this->pendingVersion($request, $user);
    }

    /**
     * Read the enrollment before releasing the account lock held by proof consumption.
     */
    public function pendingVersion(Request $request, User $user): ?string
    {
        $factors = $this->factors->read($request, $user);

        return $factors->hasTotp || $factors->isRecoveredSession || $factors->totpGeneration === null
            ? null : $factors->credentialVersion;
    }

    /**
     * Publish only the pending enrollment that the committed request saw.
     */
    public function publish(Request $request, User $user, StepUpConfirmationData $confirmation, string $version): void
    {
        $expires = $confirmation->verifiedAt + StepUpService::FRESHNESS;
        $secondsLeft = $expires - now()->getTimestamp();
        if ($secondsLeft > 0) {
            Cache::put($this->key($request, $user), ['expires' => $expires, 'version' => $version], $secondsLeft);
        }
    }

    /** Person and browser: another session of the same account cannot reuse the cover. */
    private function key(Request $request, User $user): string
    {
        return self::PREFIX.hash_hmac('sha256', $user->id.'|'.$request->session()->getId(), Crypt::getKey());
    }
}
