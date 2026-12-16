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

    public function execute(User $user, RevocationReasonEnum $reason): bool
    {
        try {
            $this->revokeGrants->execute($user, $reason);

            return true;
        } catch (Throwable $failure) {
            report($failure);
            try {
                Bus::dispatch((new RetryAccountMcpOAuthRevocationJob($user->id, $reason))->afterCommit());
            } catch (Throwable $dispatchFailure) {
                report($dispatchFailure);
            }

            return false;
        }
    }
}
