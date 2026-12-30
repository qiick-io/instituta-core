<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/** Sends the queued notice to the address verified before the security change. */
final class NotifyAccountConfirmationChangedAction
{
    public function execute(User $user, bool $isEmailChanged = false): void
    {
        $verifiedEmail = $user->getRawOriginal('email');
        if ($user->getRawOriginal('email_verified_at') !== null && is_string($verifiedEmail)) {
            // Routing by address keeps a pending notice from following an address change.
            $user->getConnection()->afterCommit(static function () use ($user, $verifiedEmail, $isEmailChanged): void {
                try {
                    Notification::route('mail', $verifiedEmail)->notify(new AccountConfirmationChangedNotification(emailChanged: $isEmailChanged));
                } catch (\Exception) {
                    Log::notice('Account security notification could not be sent.', ['user_public_id' => $user->public_id]);
                }
            });
        }
    }
}
