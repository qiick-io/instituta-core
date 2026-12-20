<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\StepUp\SessionConfirmationRevocationService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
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
            $revocations = app(SessionConfirmationRevocationService::class);
            $others = static fn (ConnectionInterface $sessions): Builder => $sessions
                ->table((string) config('session.table'))
                ->where('user_id', $user->getKey())
                ->when($currentSessionId !== null, fn (Builder $rows) => $rows->where('id', '!=', $currentSessionId));
            // Revoked browsers lose their identity confirmations with their sessions.
            foreach ($others(DB::connection(config('session.connection')))->pluck('id') as $sessionId) {
                $revocations->revoke((string) $user->getKey(), (string) $sessionId);
            }
            $revocations->deleteSessions(static fn (ConnectionInterface $sessions): int => $others($sessions)->delete());

            $user->setRememberToken(Str::random(60));
            $user->save();
            $this->audit->logDurably('auth', 'browser_sessions_revoked', 'Browser sessions revoked', $actor, [
                'reason' => $reason->value,
            ], $user);
        });

        return $this->revokeOAuth->execute($user, $reason);
    }
}
