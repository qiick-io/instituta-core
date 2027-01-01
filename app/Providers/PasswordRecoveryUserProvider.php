<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use SensitiveParameter;

/** Filters the password broker's account lookup without changing sign-in or email verification. */
final class PasswordRecoveryUserProvider extends EloquentUserProvider
{
    /** @param array<string, mixed> $credentials */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?User
    {
        $user = parent::retrieveByCredentials($credentials);

        return $user instanceof User && $user->canRecoverPassword() ? $user : null;
    }
}
