<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * The one fleet rule for the first super admin's password (knowledge decision 2026-11-19).
 *
 * The password must be explicitly set, must not be the well-known `password` (any case), and must satisfy
 * `Password::defaults()` in every environment, since the seeder and the installer store it with
 * the package's validatedHash(). The seeder and the installer call this class so they cannot
 * drift. Existing accounts are a separate concern: the callers decide whether to leave them
 * untouched.
 */
class InitialSuperAdminPasswordService
{
    /**
     * Why this password cannot create a super admin, or null when it can.
     *
     * @param  array<string, mixed>  $owner  the account's attributes (User::passwordOwner()), for context-specific words
     */
    public function failureReason(#[\SensitiveParameter] ?string $password, array $owner = []): ?string
    {
        if ($password === null || $password === '') {
            return 'INITIAL_SUPER_ADMIN_PASSWORD is not set.';
        }

        if (strcasecmp($password, 'password') === 0) {
            return 'INITIAL_SUPER_ADMIN_PASSWORD is the default password.';
        }

        $validator = Validator::make(['password' => $password], [
            'password' => ['required', 'string', app(PasswordPolicyService::class)->forAccount($owner)],
        ]);

        if ($validator->fails()) {
            return 'INITIAL_SUPER_ADMIN_PASSWORD does not meet Password::defaults(): '.$validator->errors()->first('password');
        }

        return null;
    }
}
