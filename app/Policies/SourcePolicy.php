<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainClientsService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainSourcesService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceScopeService;
use Illuminate\Auth\Access\Response;

/**
 * Managing sources (#201) is for owners of the source's organisation: they decide what the
 * brain reads. Reading the Sources page stays open to everyone in the perimeter.
 */
class SourcePolicy
{
    public function viewInPerimeter(User $user, Source $source, PerimeterData $perimeter): Response
    {
        return app(BrainSourcesService::class)->canView($source, $perimeter)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user, ?PerimeterData $perimeter): bool
    {
        return $perimeter?->role === RoleEnum::Owner;
    }

    public function registerLocal(User $user): bool
    {
        return app(EffectivePermissionResolverService::class)->isSuperAdmin($user);
    }

    /** Disclosure changes require a human web session even when the caller can manage the source. */
    public function manageDisclosure(User $user): bool
    {
        return request()->bearerToken() === null
            && auth('web')->id() === $user->id
            && app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanManageSourceDisclosure->value);
    }

    public function update(User $user, Source $source): bool
    {
        return $source->provider !== SourceProviderEnum::Native && $this->canManageSource($user, $source);
    }

    public function delete(User $user, Source $source): bool
    {
        return $source->provider !== SourceProviderEnum::Native && $this->canManageSource($user, $source);
    }

    public function sync(User $user, Source $source): bool
    {
        return $source->provider !== SourceProviderEnum::Native && $this->canManageSource($user, $source);
    }

    public function move(User $user, Source $source, PerimeterData $perimeter): bool
    {
        return $source->provider !== SourceProviderEnum::Native
            && $perimeter->canReadPersonalData()
            && $source->getRawOriginal('connection_id') === null
            && app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanMoveSources->value)
            && app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter, BrainResourceRegistryService::MANAGE)
                ->whereKey($source->id)->exists()
            && app(SourceScopeService::class)->resolve($perimeter, $source->scope_type, $source->scopeId()) !== null;
    }

    public function manageTrustInPerimeter(User $user, PerimeterData $perimeter): bool
    {
        return $perimeter->principalType === PrincipalTypeEnum::Person
            && app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanManageSourceTrust->value);
    }

    public function manageTrust(User $user, Source $source, PerimeterData $perimeter): bool
    {
        return $source->provider !== SourceProviderEnum::Native
            && $this->manageTrustInPerimeter($user, $perimeter)
            && app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)->whereKey($source->id)->exists();
    }

    public function managePersonalDataInPerimeter(User $user, PerimeterData $perimeter): bool
    {
        if ($perimeter->principalType !== PrincipalTypeEnum::Person || $perimeter->credentialId !== null) {
            return false;
        }

        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);

        return $organisationId !== null && (
            app(BrainClientsService::class)->ownerPerimeter($user, $organisationId)?->role === RoleEnum::Owner
            || app(EffectivePermissionResolverService::class)->hasAssignedPermission($user, PermissionEnum::CanManageSourcePersonalData->value)
        );
    }

    public function managePersonalData(User $user, Source $source, PerimeterData $perimeter): bool
    {
        return $source->provider !== SourceProviderEnum::Native
            && $this->managePersonalDataInPerimeter($user, $perimeter)
            && app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)->whereKey($source->id)->exists();
    }

    private function canManageSource(User $user, Source $source): bool
    {
        $principal = $user->principals()->active()->where('type', Principal::HUMAN_TYPE)->where('organisation_id', $source->organisation_id)->first();
        $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $source->organisation_id);

        return $perimeter !== null && app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter, BrainResourceRegistryService::MANAGE)
            ->whereKey($source->id)->exists();
    }
}
