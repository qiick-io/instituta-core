<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\BootstrapConsoleSuperAdminAction;
use App\Exceptions\InstanceSuperAdminAlreadyBootstrappedException;
use App\Models\User;
use App\Services\Authorization\InstanceSuperAdminGroupService;
use App\Services\InitialSuperAdminPasswordService;
use Illuminate\Database\Seeder;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Creates the initial super admin from `config/super_admin.php` under the shared fleet rule.
 *
 * A strong, explicitly configured password is required in every environment. Initial seeding
 * skips an existing account or completed bootstrap.
 *
 * Super-admin membership is the instance group, not a Spatie team pivot row.
 */
class CreateSuperAdminSeeder extends Seeder
{
    public function run(InitialSuperAdminPasswordService $passwordValidation): void
    {
        $this->seedSuperAdmin($passwordValidation);
    }

    /**
     * The seeded super admin, or null when the password, account, or bootstrap state forbids it.
     */
    public function seedSuperAdmin(
        InitialSuperAdminPasswordService $passwordValidation,
        ?User $authorizingAdmin = null,
    ): ?User {
        $configuredPassword = config('super_admin.password');
        $password = is_string($configuredPassword) ? $configuredPassword : null;
        $owner = User::passwordOwner((string) config('super_admin.first_name'), (string) config('super_admin.last_name'), (string) config('super_admin.email'));
        $reason = $passwordValidation->failureReason($password, $owner);

        if ($reason !== null) {
            $this->command?->warn("Skipped the initial super admin: {$reason}");

            return null;
        }

        $email = (string) config('super_admin.email');
        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            $this->command?->warn('Skipped the initial super admin: a user with the configured email already exists.');

            return null;
        }

        $user = (new User)->forceFill([
            'first_name' => (string) config('super_admin.first_name'),
            'last_name' => (string) config('super_admin.last_name'),
            'email' => $email,
            'password' => app(PasswordPolicyService::class)->validatedHash((string) $password, $owner),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $connection = $user->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        try {
            $connection->transaction(function () use ($user, $authorizingAdmin, $connection): void {
                AccessAuthorityLockService::acquire($connection, shouldAdvance: false);
                $user->save();

                if ($authorizingAdmin === null) {
                    app(BootstrapConsoleSuperAdminAction::class)->execute($user);
                } else {
                    app(InstanceSuperAdminGroupService::class)->grant($user, $authorizingAdmin);
                }
            });
        } catch (InstanceSuperAdminAlreadyBootstrappedException) {
            $this->command?->warn('Skipped the initial super admin: instance super-admin setup is already complete.');

            return null;
        }

        return $user;
    }
}
