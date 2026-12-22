<?php

namespace App\Actions\Fortify;

use App\Actions\RevokeBrowserSessionsAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Qiick\Access\Passwords\PasswordPolicyService;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules($user),
        ])->validate();

        $user->forceFill([
            'password' => app(PasswordPolicyService::class)->validatedHash($input['password'], $user),
        ]);

        app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($user);
    }
}
