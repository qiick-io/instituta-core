<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\EraseAgentLessonsAction;
use App\Actions\EraseUserInvitationsAction;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\SuperAdminMutex;
use Qiick\Audit\Erasure\AuditEraser;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'instituta:backfill-account-erasure')]
final class BackfillAccountErasureCommand extends Command
{
    protected $signature = 'instituta:backfill-account-erasure';

    protected $description = 'Remove passkeys, invitations, API key usage IPs, lessons and activity details left by earlier account erasures';

    public function handle(EraseUserInvitationsAction $eraseInvitations, EraseAgentLessonsAction $eraseLessons, AuditEraser $auditEraser): int
    {
        $passkeys = $invitations = $lessons = $activity = 0;
        $connection = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($connection);
        foreach (User::onlyTrashed()->whereLike('email', 'deleted+%@example.invalid')->lazyById() as $user) {
            if ($user->email !== 'deleted+'.$user->public_id.'@example.invalid') {
                continue;
            }

            [$removedPasskeys, $removedInvitations, $removedLessons, $scrubbedActivity] = $connection->transaction(function () use ($connection, $user, $eraseInvitations, $eraseLessons, $auditEraser): array {
                SuperAdminMutex::acquire($connection);

                return [
                    $user->passkeys()->delete(),
                    $eraseInvitations->execute($user),
                    $eraseLessons->execute([(string) $user->id], [], []),
                    // Entries whose legal hold ended after the erasure.
                    $auditEraser->erase((string) $user->id, $user->public_id, AuditEraser::ANONYMISE)->changed(),
                ];
            });
            $passkeys += $removedPasskeys;
            $invitations += $removedInvitations;
            $lessons += $removedLessons;
            $activity += $scrubbedActivity;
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
        foreach ($erasedPrincipals->lazyById() as $principal) {
            $lessons += $connection->transaction(function () use ($connection, $eraseLessons, $principal): int {
                SuperAdminMutex::acquire($connection);

                return $eraseLessons->execute([], [$principal->id], [$principal->id]);
            });
        }

        $this->info("Removed {$passkeys} passkeys and {$invitations} invitations and cleared {$keys} API key IPs.");
        $this->info("Removed {$lessons} lesson records.");
        $this->info("Scrubbed {$activity} activity entries.");

        return self::SUCCESS;
    }
}
