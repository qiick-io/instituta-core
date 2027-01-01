<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\NotifyAccountConfirmationChangedAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Actions\RevokeMcpOAuthAfterAccountChangeAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\StepUp\SessionConfirmationRevocationService;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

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

        $passwordHash = app(PasswordPolicyService::class)->validatedHash($input['password'], $user);

        $user->getConnection()->transaction(function () use ($user, $passwordHash): void {
            app(SessionConfirmationRevocationService::class)->lockAccount((string) $user->id);
            $current = User::query()->lockForUpdate()->find($user->id);

            // The email may have changed since the broker checked the reset token.
            if ($current === null || ! $current->hasVerifiedEmail() || $current->email !== $user->email
                || $current->getRawOriginal('email_set_at') !== $user->getRawOriginal('email_set_at')) {
                throw ValidationException::withMessages(['email' => __(PasswordBroker::INVALID_TOKEN)]);
            }

            $user->setRawAttributes($current->getAttributes(), sync: true)->forceFill(['password' => $passwordHash]);
            app(ForgetIdempotencyKeysAction::class)->forAccountRecovery($user, $user);
            app(RevokeBrowserSessionsAction::class)->afterCredentialsChange($user);
            $user->getConnection()->afterCommit(fn () => app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, RevocationReasonEnum::SessionsRevoked, actor: $user));
            app(NotifyAccountConfirmationChangedAction::class)->execute($user);
        });
    }
}
