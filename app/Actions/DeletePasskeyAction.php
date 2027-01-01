<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Removes a passkey unless it is the only way the account can sign in. The package's own
 * action deletes without looking, which would lock a passkey-only account out.
 */
final class DeletePasskeyAction extends DeletePasskey
{
    public function __construct(private readonly RevokeMcpOAuthAfterAccountChangeAction $revokeOAuth) {}

    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        if ($user instanceof User && $user->password === null
            && ! $user->passkeys()->whereKeyNot($passkey->getKey())->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'passkey' => __('This passkey is the only way to sign in. Add another passkey or set a password first.'),
            ]);
        }

        parent::__invoke($user, $passkey);

        if ($user instanceof User) {
            $user->getConnection()->afterCommit(function () use ($user): void {
                if ($this->revokeOAuth->execute($user, RevocationReasonEnum::TwoFactorDisabled, actor: $user)) {
                    return;
                }

                $message = __('Passkey removed. Connected app revocation is incomplete.');
                abort_if(request()->expectsJson(), 503, $message);
                Inertia::flash('toast', ['type' => 'error', 'message' => $message]);
            });
        }
    }
}
