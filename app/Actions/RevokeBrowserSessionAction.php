<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\StepUp\SessionConfirmationRevocationService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Sign one of the user's other browsers out and invalidate its remember-me cookie.
 *
 * shortcut: the token is shared across browsers until remember-me credentials are tracked per browser.
 */
final class RevokeBrowserSessionAction
{
    public function execute(User $user, string $sessionId): void
    {
        $user->getConnection()->transaction(function () use ($user, $sessionId): void {
            $revocations = app(SessionConfirmationRevocationService::class);
            // A revoked browser loses its identity confirmations with its session. The account lock comes first.
            $revocations->revoke((string) $user->getKey(), $sessionId);
            $revocations->deleteSessions(static function (ConnectionInterface $sessions) use ($user, $sessionId): void {
                $deleted = $sessions->table((string) config('session.table'))
                    ->where('user_id', $user->getKey())
                    ->where('id', $sessionId)
                    ->delete();

                if ($deleted > 0) {
                    $user->setRememberToken(Str::random(60));
                    $user->save();
                }
            });
        });
    }
}
