<?php

declare(strict_types=1);

namespace App\Policies;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\BrainClientsService;
use App\Services\Mcp\McpActingCredentialService;

/**
 * The organisation owner manages products under its own company and clients.
 */
final class ProductPolicy
{
    public function __construct(
        private readonly BrainClientsService $clients,
        private readonly McpActingCredentialService $people,
    ) {}

    public function viewAny(User $user, Company $company): bool
    {
        return $this->clients->canManageProducts($user, $company);
    }

    public function create(User $user, Company $company): bool
    {
        return $this->viewAny($user, $company);
    }

    public function view(User $user, Product $product): bool
    {
        $company = $product->company;

        return $company instanceof Company
            && $this->viewAny($user, $company);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->view($user, $product);
    }

    /** An owner of the product itself, without area or folder limits, sets how agents learn there. */
    public function manageAgentLessons(User $user, Product $product): bool
    {
        $perimeter = $this->people->perimeterOf($user, $product->company?->organisation_id, ScopeTypeEnum::Product, $product->id);

        return $perimeter?->role === RoleEnum::Owner && ! $perimeter->isLimited();
    }
}
