<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Principal;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\Access\Principals\PrincipalDirectory;

/**
 * Deactivation / expiry cascades: owned agent principals and keys stop working.
 */
final class PrincipalLifecycleService
{
    public function deactivate(Principal $principal): Principal
    {
        return DB::transaction(function () use ($principal): Principal {
            $now = now();
            app(PrincipalDirectory::class)->deactivate(AccessPrincipal::query()->findOrFail($principal->id), DeactivationReasonEnum::Offboarded);

            $ownedIds = Principal::query()
                ->where('owner_principal_id', $principal->id)
                ->pluck('id')
                ->all();

            ApiKey::query()
                ->whereIn('owner_principal_id', [$principal->id, ...$ownedIds])
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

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
