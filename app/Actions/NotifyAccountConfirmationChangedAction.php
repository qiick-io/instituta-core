<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/** Sends the queued notice to the address that was on the account before the security change. */
final class NotifyAccountConfirmationChangedAction
{
    public function execute(User $user, bool $isEmailChanged = false): void
    {
        $previousEmail = $user->getRawOriginal('email');
        if (is_string($previousEmail) && ($isEmailChanged || $user->getRawOriginal('email_verified_at') !== null)) {
            // Routing by address keeps a pending notice from following an address change.
            $user->getConnection()->afterCommit(static function () use ($user, $previousEmail, $isEmailChanged): void {
                try {
                    Notification::route('mail', $previousEmail)->notify(new AccountConfirmationChangedNotification(emailChanged: $isEmailChanged));
                } catch (\Exception) {
                    Log::notice('Account security notification could not be sent.', ['user_public_id' => $user->public_id]);
                }
            });
        }
    }
}
