<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Laravel\Fortify\Fortify;

/** Claims one saved code under the same row lock for sign-in and replacement enrollment. */
final class ConsumeSavedRecoveryCodeAction
{
    public function execute(User $user, #[\SensitiveParameter] string $code): bool
    {
        return $user->getConnection()->transaction(function () use ($user, $code): bool {
            $live = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $codes = $live->recoveryCodes();

            foreach ($codes as $index => $candidate) {
                if (hash_equals($candidate, $code)) {
                    unset($codes[$index]);
                    $live->forceFill([
                        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(array_values($codes), JSON_THROW_ON_ERROR)),
                    ])->save();

                    return true;
                }
            }

            return false;
        });
    }
}
