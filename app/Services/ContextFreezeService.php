<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ContextFreeze;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Models\VaultVersion;
use App\Notifications\FreezeActivatedNotification;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Emergency freeze / unfreeze against a signed vault version (Artisan only in MVP).
 */
final class ContextFreezeService
{
    public function freeze(
        VaultVersion $vault,
        Principal $principal,
        string $reason,
        ?string $companyId = null,
        ?string $productId = null,
    ): ContextFreeze {
        if ($vault->organisation_id !== $principal->organisation_id) {
            throw new InvalidArgumentException('Vault version is outside the principal organisation.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Freeze reason is required.');
        }

        return DB::transaction(function () use ($vault, $principal, $reason, $companyId, $productId): ContextFreeze {
            // The global order: the principal, the organisation, then the rows. Proposals and lesson decisions keep it too.
            app(CredentialLockService::class)->share($principal->id, null);
            Organisation::query()->lockForUpdate()->findOrFail($vault->organisation_id, ['id']);
            $vault = VaultVersion::query()->lockForUpdate()->findOrFail($vault->id);

            if ($vault->sync_source_id !== null) {
                throw new InvalidArgumentException('This vault snapshot is still being published.');
            }

            if ($vault->pruned_at !== null) {
                throw new InvalidArgumentException('This vault snapshot is no longer retained.');
            }

            ContextFreeze::query()
                ->active()
                ->where('organisation_id', $vault->organisation_id)
                ->when($companyId === null, fn ($q) => $q->whereNull('company_id'), fn ($q) => $q->where('company_id', $companyId))
                ->when($productId === null, fn ($q) => $q->whereNull('product_id'), fn ($q) => $q->where('product_id', $productId))
                ->update(['lifted_at' => now()]);

            $freeze = ContextFreeze::query()->create([
                'organisation_id' => $vault->organisation_id,
                'company_id' => $companyId,
                'product_id' => $productId,
                'vault_version_id' => $vault->id,
                'reason' => $reason,
                'frozen_by_principal_id' => $principal->id,
                'frozen_at' => now(),
                'lifted_at' => null,
            ]);

            $principal->loadMissing('user');
            app(ActivityEventLoggerService::class)->freezeCreated(
                $freeze,
                $principal->user instanceof User ? $principal->user : null,
            );

            app(NotifyOrganisationUsersService::class)->notify(
                $freeze->organisation_id,
                new FreezeActivatedNotification($freeze),
            );

            return $freeze;
        });
    }

    public function unfreeze(ContextFreeze $freeze, ?Principal $actor = null): ContextFreeze
    {
        if ($freeze->lifted_at !== null) {
            return $freeze;
        }

        $freeze->forceFill(['lifted_at' => now()])->save();

        $actor?->loadMissing('user');
        app(ActivityEventLoggerService::class)->freezeLifted(
            $freeze,
            $actor?->user instanceof User ? $actor->user : null,
        );

        return $freeze->refresh();
    }
}
