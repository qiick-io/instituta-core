<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\User;
use App\Services\BrainClientsService;

/**
 * Agency-portal decisions on client companies: the actor must be an organisation
 * owner and the company must be a client of that organisation.
 */
final class CompanyPolicy
{
    public function __construct(
        private readonly BrainClientsService $clients,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->clients->ownerOrganisationIdFor($user) !== null;
    }

    public function create(User $user): bool
    {
        return $this->clients->ownerOrganisationIdFor($user) !== null;
    }

    public function view(User $user, Company $company): bool
    {
        return $this->clients->canOwnerManage($user, $company);
    }

    public function update(User $user, Company $company): bool
    {
        return $this->clients->canOwnerManage($user, $company);
    }

    /**
     * The lesson defaults of a client reach all its products, so they need an owner of the whole
     * organisation, who may set each of these products too.
     */
    public function manageAgentLessons(User $user, Company $company): bool
    {
        $perimeter = $this->clients->ownerPerimeter($user, $company->organisation_id);

        return $perimeter?->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }

    public function delete(User $user, Company $company): bool
    {
        return $this->clients->canOwnerManage($user, $company);
    }
}
