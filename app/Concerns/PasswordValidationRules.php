<?php

declare(strict_types=1);

namespace App\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Passwords\PasswordPolicyService;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @param  ?Authenticatable  $owner  the account whose password is set when it is not the signed-in user (a reset)
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function passwordRules(?Authenticatable $owner = null): array
    {
        return ['required', 'string', $owner === null ? Password::default() : app(PasswordPolicyService::class)->forAccount($owner), 'confirmed'];
    }

    /**
     * Get the validation rules used to validate the current password.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function currentPasswordRules(): array
    {
        return ['bail', 'required', 'string', 'current_password'];
    }
}
