<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PermissionEnum;
use App\Models\GitCredential;
use App\Models\User;
use App\Notifications\GitCredentialExpiringNotification;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\NotifyOrganisationUsersService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Notifies organisation admins 14 days and 1 day before a Git credential expires (#492).
 */
#[AsCommand(name: 'instituta:notify-expiring-git-credentials')]
class InstitutaNotifyExpiringGitCredentialsCommand extends Command
{
    protected $signature = 'instituta:notify-expiring-git-credentials';

    protected $description = 'Notify admins when organisation Git credentials are about to expire';

    /** @var list<int> */
    private const array WARNING_DAYS = [14, 1];

    public function handle(
        NotifyOrganisationUsersService $notify,
        EffectivePermissionResolverService $permissions,
    ): int {
        $sent = 0;

        foreach (self::WARNING_DAYS as $days) {
            $windowStart = Carbon::now()->addDays($days);
            $windowEnd = Carbon::now()->addDays($days + 1);

            $credentials = GitCredential::query()
                ->where('access_expires_at', '>', $windowStart)
                ->where('access_expires_at', '<=', $windowEnd)
                ->get();

            foreach ($credentials as $credential) {
                if ($this->alreadyNotified($credential, $days)) {
                    continue;
                }

                $admins = $notify->usersForOrganisation($credential->organisation_id)
                    ->filter(fn (User $user): bool => $permissions->hasPermission(
                        $user,
                        PermissionEnum::CanManageGitCredentials->value,
                    ));

                foreach ($admins as $admin) {
                    $admin->notify(new GitCredentialExpiringNotification(
                        credential: $credential,
                        expiresAtIso: $credential->expires_at->toIso8601String(),
                        daysRemaining: $days,
                    ));
                }

                if ($admins->isNotEmpty()) {
                    $sent++;
                }
            }
        }

        $this->info("Notified for {$sent} expiring Git credential window(s).");

        return self::SUCCESS;
    }

    private function alreadyNotified(GitCredential $credential, int $daysRemaining): bool
    {
        return DB::table('notifications')
            ->where('type', GitCredentialExpiringNotification::class)
            ->where('data', 'like', '%"git_credential_id":"'.$credential->id.'"%')
            ->where('data', 'like', '%"days_remaining":'.$daysRemaining.'%')
            ->exists();
    }
}
