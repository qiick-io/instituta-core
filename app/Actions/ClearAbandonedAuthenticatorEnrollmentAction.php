<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Clears an authenticator setup that was started and never confirmed, without Fortify's disable
 * event, which would replace a passkey holder's recovery codes and revoke connected apps.
 *
 * Runs under the account's row lock, which a passkey registration takes before it decides
 * whether the account still needs recovery codes: the two never judge each other's old state.
 */
final class ClearAbandonedAuthenticatorEnrollmentAction
{
    /** @param string $secret the stored (encrypted) secret of the enrollment the caller saw */
    public function execute(User $user, #[\SensitiveParameter] string $secret): void
    {
        DB::transaction(static function () use ($user, $secret): void {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // Only that enrollment, and only while it is unconfirmed: a code confirmed or a new
            // enrollment started since then is another one.
            $isCleared = User::query()->whereKey($user->id)->where('two_factor_secret', $secret)
                ->whereNull('two_factor_confirmed_at')->update(['two_factor_secret' => null]) === 1;

            if ($isCleared) {
                // Enabling replaced the recovery codes: a passkey still needs them, an account without one does not.
                User::query()->whereKey($user->id)->whereNull('two_factor_secret')->whereDoesntHave('passkeys')
                    ->update(['two_factor_recovery_codes' => null]);
            }
        });
    }
}
