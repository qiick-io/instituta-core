<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\EraseUserInvitationsAction;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'instituta:backfill-account-erasure')]
final class BackfillAccountErasureCommand extends Command
{
    protected $signature = 'instituta:backfill-account-erasure';

    protected $description = 'Remove passkeys, invitations and API key usage IPs left by earlier account erasures';

    public function handle(EraseUserInvitationsAction $eraseInvitations): int
    {
        $passkeys = $invitations = 0;
        foreach (User::onlyTrashed()->whereLike('email', 'deleted+%@example.invalid')->lazyById() as $user) {
            if ($user->email !== 'deleted+'.$user->public_id.'@example.invalid') {
                continue;
            }

            [$removedPasskeys, $removedInvitations] = DB::transaction(fn (): array => [
                $user->passkeys()->delete(),
                $eraseInvitations->execute($user),
            ]);
            $passkeys += $removedPasskeys;
            $invitations += $removedInvitations;
        }

        // Principal tombstones retain the link to already-revoked keys after the user link is removed.
        $erasedPrincipals = Principal::query()->whereNull('user_id')->whereNull('owner_principal_id')
            ->whereNotNull('deactivated_at')->where(function ($principals): void {
                $principals->where(fn ($subject) => $subject->where('name', 'Erased user')
                    ->where('deactivation_reason', DeactivationReasonEnum::Erased))
                    ->orWhere(fn ($owned) => $owned->where('name', 'Erased owner')
                        ->where('deactivation_reason', DeactivationReasonEnum::OwnerDeactivated));
            })->select('id');
        $keys = ApiKey::query()->whereIn('owner_principal_id', $erasedPrincipals)->whereNotNull('revoked_at')
            ->whereNotNull('last_used_ip')->update(['last_used_ip' => null]);

        $this->info("Removed {$passkeys} passkeys and {$invitations} invitations and cleared {$keys} API key IPs.");

        return self::SUCCESS;
    }
}
