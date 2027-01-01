<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\RetryAccountMcpOAuthRevocationJob;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Throwable;

/** Attempts cleanup before returning, and retries any interrupted account sweep. */
final readonly class RevokeMcpOAuthAfterAccountChangeAction
{
    public function __construct(private RevokeUserOAuthGrantsAction $revokeGrants) {}

    /** Sweep a committed deactivation, skipping accounts that are already active again. */
    public function executeForInactiveAccount(User $user): bool
    {
        return ! User::query()->useWritePdo()->whereKey($user->id)->where('is_active', false)->exists()
            || $this->execute($user, RevocationReasonEnum::SessionsRevoked, shouldOnlyRevokeInactiveAccount: true);
    }

    public function execute(User $user, RevocationReasonEnum $reason, bool $shouldOnlyRevokeInactiveAccount = false): bool
    {
        try {
            // TODO: Forward the actor here and on retries once qiick-io/laravel-mcp-oauth#246 is available.
            $this->revokeGrants->execute($user, $reason);

            return true;
        } catch (Throwable $failure) {
            report($failure);
            try {
                Bus::dispatch((new RetryAccountMcpOAuthRevocationJob($user->id, $reason, $shouldOnlyRevokeInactiveAccount))->afterCommit());
            } catch (Throwable $dispatchFailure) {
                report($dispatchFailure);
            }

            return false;
        }
    }
}
