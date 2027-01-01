<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebPushEndReasonEnum;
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
        private EndWebPushSubscriptionsAction $endPhones,
    ) {}

    public function execute(User $user, ?string $currentSessionId, User $actor): bool
    {
        $reason = $currentSessionId === null ? RevocationReasonEnum::SessionsRevoked : RevocationReasonEnum::SignedOutEverywhere;

        $user->getConnection()->transaction(function () use ($user, $currentSessionId, $actor, $reason): void {
            $this->deleteDatabaseSessions($user, $currentSessionId);

            $user->setRememberToken(Str::random(60));
            $user->save();
            $this->endPhones->execute($user, WebPushEndReasonEnum::SessionsRevoked);
            $this->audit->logDurably('auth', 'browser_sessions_revoked', 'Browser sessions revoked', $actor, [
                'reason' => $reason->value,
            ], $user);
        });

        return $this->revokeOAuth->execute($user, $reason, actor: $actor);
    }

    /** Save the credential change and invalidate other browsers in the same transaction. */
    public function afterCredentialsChange(User $user, ?string $currentSessionId = null): void
    {
        $user->getConnection()->transaction(function () use ($user, $currentSessionId): void {
            if (config('session.driver') === 'database'
                && DB::connection(config('session.connection'))->getName() === $user->getConnection()->getName()) {
                $this->deleteDatabaseSessions($user, $currentSessionId);
            }

            // The generation also covers other stores and requests already writing a session.
            $user->browser_session_version = (string) Str::uuid();
            $user->setRememberToken(Str::random(60));
            $user->save();
            $this->endPhones->execute($user, WebPushEndReasonEnum::SessionsRevoked);
        });
    }

    private function deleteDatabaseSessions(User $user, ?string $currentSessionId): void
    {
        $revocations = app(SessionConfirmationRevocationService::class);
        $revocations->lockAccount((string) $user->getKey());
        $others = static fn (ConnectionInterface $sessions): Builder => $sessions
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->when($currentSessionId !== null, fn (Builder $rows) => $rows->where('id', '!=', $currentSessionId));
        // Revoked browsers lose their identity confirmations with their sessions.
        foreach ($others(DB::connection(config('session.connection')))->pluck('id') as $sessionId) {
            $revocations->revoke((string) $user->getKey(), (string) $sessionId);
        }
        $revocations->deleteSessions(static fn (ConnectionInterface $sessions): int => $others($sessions)->delete());
    }
}
