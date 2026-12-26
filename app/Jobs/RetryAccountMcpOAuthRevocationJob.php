<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Retries the account sweep even when the factor or browser mutation can no longer be replayed. */
final class RetryAccountMcpOAuthRevocationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public bool $shouldOnlyRevokeInactiveAccount = false;

    public function __construct(public readonly int $userId, public readonly RevocationReasonEnum $reason, bool $shouldOnlyRevokeInactiveAccount = false)
    {
        $this->shouldOnlyRevokeInactiveAccount = $shouldOnlyRevokeInactiveAccount;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(RevokeUserOAuthGrantsAction $revokeGrants): void
    {
        $user = User::query()->useWritePdo()
            ->when($this->shouldOnlyRevokeInactiveAccount, fn ($users) => $users->where('is_active', false))
            ->find($this->userId);
        if ($user !== null) {
            $revokeGrants->execute($user, $this->reason);
        }
    }
}
