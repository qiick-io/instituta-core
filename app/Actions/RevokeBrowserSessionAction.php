<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\StepUp\SessionConfirmationRevocationService;
use Illuminate\Support\Facades\DB;

/**
 * Sign one of the user's other browsers out by deleting its session row.
 *
 * ponytail: a browser with a remember-me cookie signs back in silently; cycling the
 * remember token is left to "sign out all other browsers", which affects every device.
 */
final class RevokeBrowserSessionAction
{
    public function execute(User $user, string $sessionId): void
    {
        // With a separate session connection the row is gone before the proof commits: a failure
        // after this point leaves the browser signed out and the proof unused.
        DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->where('id', $sessionId)
            ->delete();
        // A revoked browser loses its identity confirmations with its session.
        app(SessionConfirmationRevocationService::class)->revoke((string) $user->getKey(), $sessionId);
    }
}
