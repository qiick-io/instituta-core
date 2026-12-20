<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;

/**
 * Fortify verifies the code against the instance the request loaded and saves that instance. An
 * enrollment replaced or cleared since then would be confirmed with a secret the account no
 * longer has: the row is locked and reloaded first.
 */
final class ConfirmTwoFactorAuthenticationAction extends ConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     */
    public function __invoke($user, $code): void
    {
        DB::transaction(function () use ($user, $code): void {
            if ($user instanceof User) {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $user->refresh();
            }

            parent::__invoke($user, $code);
        });
    }
}
