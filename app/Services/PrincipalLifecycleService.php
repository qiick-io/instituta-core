<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RevokeMcpOAuthAfterAccountChangeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviteeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviterAction;
use App\Models\Principal;
use App\Models\User;
use App\Services\Mcp\McpOAuthGrantService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;

/**
 * Deactivation / expiry cascades: owned agent principals and keys stop working.
 */
final class PrincipalLifecycleService
{
    /** Revoke keys across the account's organisations while the activation transaction holds the credential mutex. */
    public function revokeApiKeysForUser(User $user, ?User $actor = null): void
    {
        $principalIds = array_values($user->principals()->where('type', Principal::HUMAN_TYPE)->get(['id'])
            ->map(static fn (Principal $principal): string => $principal->id)->all());

        if ($principalIds !== []) {
            app(ForgetIdempotencyKeysAction::class)->forPrincipals($principalIds, isAccountDeactivation: true, actor: $actor);
        }
    }

    /** Repair existing inactive accounts during upgrade. A rerun only revokes remaining credentials. */
    public function revokeCredentialsForInactiveUsers(): bool
    {
        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);
        $oauthGrants = app(McpOAuthGrantService::class);
        $revokeOAuth = app(RevokeMcpOAuthAfterAccountChangeAction::class);
        $isComplete = true;

        foreach (User::query()->where('is_active', false)->lazyById() as $user) {
            $connection->transaction(function () use ($connection, $user): void {
                AccessAuthorityLockService::acquire($connection, shouldAdvance: false);
                if (User::query()->whereKey($user->id)->where('is_active', false)->exists()) {
                    $this->revokeApiKeysForUser($user);
                }
            });

            if ($oauthGrants->hasActiveForUser($user) && ! $revokeOAuth->executeForInactiveAccount($user, actor: null)) {
                $isComplete = false;
            }
        }

        return $isComplete;
    }

    public function deactivate(Principal $principal, ?User $actor = null): Principal
    {
        return DB::transaction(function () use ($principal, $actor): Principal {
            // First in the global lock order (CredentialLockService): the mutex, the subtree's principals
            // and keys; then revoke them and clear their Idempotency-Keys (#379) before the directory writes.
            $revokedKeyPrincipalIds = app(ForgetIdempotencyKeysAction::class)->forPrincipals([$principal->id], actor: $actor);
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

            $activity = activity('keys')
                ->performedOn($principal)
                ->event('principal.deactivated')
                ->withProperties([
                    'organisation_id' => $principal->organisation_id,
                    'owned_principal_ids' => $ownedIds,
                    'revoked_key_principal_ids' => $revokedKeyPrincipalIds,
                ]);
            ($actor === null ? $activity->causedByAnonymous() : $activity->causedBy($actor))->log('principal.deactivated');

            return $principal->refresh();
        });
    }
}
