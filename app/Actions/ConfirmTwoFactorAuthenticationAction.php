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
                // A locking read returns the committed row. A plain one may answer from the snapshot an earlier
                // read of this transaction fixed, and that is where the proof's factor check runs.
                $user->refreshForUpdate();
            }

            parent::__invoke($user, $code);
        });
    }
}
