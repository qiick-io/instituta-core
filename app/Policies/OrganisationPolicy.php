<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainClientsService;

/** Oversight of every Connected app, and the lesson defaults, in the selected organisation. */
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

        return $this->manageAgentLessons($user, $organisation);
    }

    /** The lesson defaults of the organisation reach every product that has no settings of its own. */
    public function manageAgentLessons(User $user, Organisation $organisation): bool
    {
        $perimeter = $this->clients->ownerPerimeter($user, $organisation->id);

        return $perimeter?->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }
}
