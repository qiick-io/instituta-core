<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviteeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviterAction;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * Deactivation / expiry cascades: owned agent principals and keys stop working.
 */
final class PrincipalLifecycleService
{
    /** Revoke keys across the account's organisations while the activation transaction holds the credential mutex. */
    public function revokeApiKeysForUser(User $user): void
    {
        $principalIds = array_values($user->principals()->where('type', Principal::HUMAN_TYPE)->get(['id'])
            ->map(static fn (Principal $principal): string => $principal->id)->all());

        if ($principalIds !== []) {
            app(ForgetIdempotencyKeysAction::class)->forPrincipals($principalIds, CredentialKindEnum::ApiKey);
        }
    }

    public function deactivate(Principal $principal): Principal
    {
        return DB::transaction(function () use ($principal): Principal {
            // First in the global lock order (CredentialLockService): the mutex, the subtree's principals
            // and keys; then revoke them and clear their Idempotency-Keys (#379) before the directory writes.
            $revokedKeyPrincipalIds = app(ForgetIdempotencyKeysAction::class)->forPrincipals([$principal->id]);
            $ownedIds = Principal::query()->where('owner_principal_id', $principal->id)->pluck('id')->all();
            app(PrincipalDirectoryContract::class)->deactivate(AccessPrincipal::query()->findOrFail($principal->id), DeactivationReasonEnum::Offboarded);

            // AccessDirectory updates skip Eloquent model events; revoke invitations here.
            if ($principal->user_id !== null) {
                $member = User::query()->find($principal->user_id);

                if ($member instanceof User) {
                    app(RevokePendingOrganisationInvitationsForInviterAction::class)
                        ->execute($member, $principal->organisation_id);
                    app(RevokePendingOrganisationInvitationsForInviteeAction::class)
                        ->execute((string) $member->email, $principal->organisation_id);
                }
            }

            activity('keys')
                ->performedOn($principal)
                ->event('principal.deactivated')
                ->withProperties([
                    'organisation_id' => $principal->organisation_id,
                    'owned_principal_ids' => $ownedIds,
                    'revoked_key_principal_ids' => $revokedKeyPrincipalIds,
                ])
                ->log('principal.deactivated');

            return $principal->refresh();
        });
    }
}
