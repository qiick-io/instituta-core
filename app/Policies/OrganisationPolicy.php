<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainClientsService;

/** Grant oversight covers every Connected app in the selected organisation. */
final readonly class OrganisationPolicy
{
    public function __construct(
        private BrainClientsService $clients,
        private EffectivePermissionResolverService $permissions,
    ) {}

    public function manageMcpGrants(User $user, Organisation $organisation): bool
    {
        if ($this->permissions->isSuperAdmin($user)) {
            return true;
        }

        $perimeter = $this->clients->ownerPerimeter($user, $organisation->id);

        return $perimeter?->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }
}
