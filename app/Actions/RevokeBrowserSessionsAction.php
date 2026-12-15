<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Invalidates the account's browser sessions, remember token and independent MCP credentials.
 */
final readonly class RevokeBrowserSessionsAction
{
    public function __construct(
        private RevokeMcpOAuthAfterAccountChangeAction $revokeOAuth,
        private ActivityEventLoggerService $audit,
    ) {}

    public function execute(User $user, ?string $currentSessionId, User $actor): bool
    {
        $reason = $currentSessionId === null ? RevocationReasonEnum::SessionsRevoked : RevocationReasonEnum::SignedOutEverywhere;

        $user->getConnection()->transaction(function () use ($user, $currentSessionId, $actor, $reason): void {
            DB::connection(config('session.connection'))
                ->table((string) config('session.table'))
                ->where('user_id', $user->getKey())
                ->when($currentSessionId !== null, fn ($sessions) => $sessions->where('id', '!=', $currentSessionId))
                ->delete();

            $user->setRememberToken(Str::random(60));
            $user->save();
            $this->audit->logDurably('auth', 'browser_sessions_revoked', 'Browser sessions revoked', $actor, [
                'reason' => $reason->value,
            ], $user);
        });

        return $this->revokeOAuth->execute($user, $reason);
    }
}
