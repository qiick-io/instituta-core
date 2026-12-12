<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviteeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviterAction;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;

/**
 * Deactivation / expiry cascades: owned agent principals and keys stop working.
 */
final class PrincipalLifecycleService
{
    public function deactivate(Principal $principal): Principal
    {
        return DB::transaction(function () use ($principal): Principal {
            $now = now();
            app(PrincipalDirectoryContract::class)->deactivate(AccessPrincipal::query()->findOrFail($principal->id), DeactivationReasonEnum::Offboarded);

            $ownedIds = Principal::query()
                ->where('owner_principal_id', $principal->id)
                ->pluck('id')
                ->all();

            $keys = ApiKey::query()->whereIn('owner_principal_id', [$principal->id, ...$ownedIds]);
            (clone $keys)->whereNull('revoked_at')->update(['revoked_at' => $now]);
            app(ForgetIdempotencyKeysAction::class)->execute(array_values($keys->pluck('id')->all()));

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
                    'revoked_key_principal_ids' => [$principal->id, ...$ownedIds],
                ])
                ->log('principal.deactivated');

            return $principal->refresh();
        });
    }
}
