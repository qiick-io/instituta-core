<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/** Sends the queued notice to the address verified when the factor changed. */
final class NotifyAccountConfirmationChangedAction
{
    public function execute(User $user): void
    {
        if ($user->hasVerifiedEmail()) {
            // Routing by address keeps a pending notice from following a later address change.
            $verifiedEmail = $user->email;
            $user->getConnection()->afterCommit(static function () use ($user, $verifiedEmail): void {
                try {
                    Notification::route('mail', $verifiedEmail)->notify(new AccountConfirmationChangedNotification);
                } catch (\Exception) {
                    Log::notice('Account security notification could not be sent.', ['user_public_id' => $user->public_id]);
                }
            });
        }
    }
}
