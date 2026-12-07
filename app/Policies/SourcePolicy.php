<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainRequestScopeService;

/**
 * Managing sources (#201) is for owners of the source's organisation: they decide what the
 * brain reads. Reading the Sources page stays open to everyone in the perimeter.
 */
class SourcePolicy
{
    public function create(User $user, ?PerimeterData $perimeter): bool
    {
        return $perimeter?->role === RoleEnum::Owner;
    }

    public function registerLocal(User $user): bool
    {
        return app(EffectivePermissionResolverService::class)->isSuperAdmin($user);
    }

    public function update(User $user, Source $source): bool
    {
        return $this->canManageSource($user, $source);
    }

    public function delete(User $user, Source $source): bool
    {
        return $this->canManageSource($user, $source);
    }

    public function sync(User $user, Source $source): bool
    {
        return $this->canManageSource($user, $source);
    }

    private function canManageSource(User $user, Source $source): bool
    {
        $principal = $user->principals()->active()->where('type', Principal::HUMAN_TYPE)->where('organisation_id', $source->organisation_id)->first();
        $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $source->organisation_id);

        return $perimeter !== null && app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter, BrainResourceRegistryService::MANAGE)
            ->whereKey($source->id)->exists();
    }
}
