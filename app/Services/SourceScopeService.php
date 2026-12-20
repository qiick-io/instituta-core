<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;

/** Source ownership stays inside the same organisation and needs an unrestricted human owner grant. */
final readonly class SourceScopeService
{
    public function __construct(
        private PerimeterScopeColumnsService $columns,
        private BrainPerimeterQueryService $perimeters,
        private SessionPerimeterService $sessions,
        private BrainClientsService $clients,
    ) {}

    public function resolve(PerimeterData $session, ScopeTypeEnum $type, string $id): ?PerimeterData
    {
        $organisationId = $this->columns->columnsFor($session)[0];
        if (! $session->canReadPersonalData() || $organisationId === null) {
            return null;
        }

        if ($this->columns->forScope($type, $id)[0] !== $organisationId) {
            return null;
        }

        $scope = new PerimeterData(
            $session->principalId, $session->principalType, $type, $id, RoleEnum::Owner, VisibilityEnum::Restricted,
        );

        return $this->perimeters->allowsUnrestrictedScope($scope, BrainResourceRegistryService::MANAGE) ? $scope : null;
    }

    /**
     * The same grant checks drive the picker and the write. Only Client-page owners
     * can create new clients or products from the review step.
     *
     * @return array{organisation: string, default_id: string, can_create_client: bool, options: list<array{id: string, type: string, name: string, company_id: string|null, company_name: string|null, company_kind: string|null, company_logo_url: string|null, can_create_product: bool}>}|null
     */
    public function options(PerimeterData $session, User $user): ?array
    {
        $principal = $this->sessions->personPrincipal($user);
        $organisation = $principal?->organisation;
        if (! $session->canReadPersonalData() || $principal === null || $principal->id !== $session->principalId || $organisation === null) {
            return null;
        }

        $canCreateClient = $this->clients->ownerOrganisationIdFor($user) === $organisation->id;
        $manageableCompanyIds = $canCreateClient
            ? $this->clients->visibleCompanies($user, $organisation->id, BrainResourceRegistryService::MANAGE)->pluck('id')->flip()
            : collect();
        // The switcher is a view. List every eligible destination in the actor's organisation in one pass per scope type.
        $organisationScope = new PerimeterData(
            $session->principalId, $session->principalType, ScopeTypeEnum::Organisation,
            $organisation->id, $session->role, $session->maxVisibility,
        );
        $allowed = $this->perimeters->unrestrictedScopeKeys($organisationScope, BrainResourceRegistryService::MANAGE);
        $scopeIds = [];
        foreach (array_keys($allowed) as $record) {
            [$table, $id] = explode(':', $record, 2);
            $scopeIds[$table][] = $id;
        }
        $products = Product::query()->useWritePdo()->whereKey($scopeIds['scope-products'] ?? [])
            ->orderBy('name')->get(['id', 'company_id', 'name']);
        $companies = Company::query()->useWritePdo()->whereKey([...($scopeIds['scope-companies'] ?? []), ...$products->pluck('company_id'),
        ])->orderBy('name')->get(['id', 'name', 'kind', 'logo_path']);
        $options = [];

        if (isset($allowed['scope-organisations:'.$organisation->id])) {
            $options[] = $this->option(ScopeTypeEnum::Organisation, $organisation->id, $organisation->name);
        }
        foreach ($companies as $company) {
            $canCreateProduct = $manageableCompanyIds->has($company->id);
            if (isset($allowed['scope-companies:'.$company->id])) {
                $options[] = $this->option(ScopeTypeEnum::Company, $company->id, $company->name, $company, $canCreateProduct);
            }
            foreach ($products->where('company_id', $company->id) as $product) {
                $options[] = $this->option(ScopeTypeEnum::Product, $product->id, $product->name, $company, $canCreateProduct);
            }
        }

        return [
            'organisation' => $organisation->name,
            'default_id' => $session->scopeId,
            'can_create_client' => $canCreateClient,
            'options' => $options,
        ];
    }

    /** @return array{id: string, type: string, name: string, company_id: string|null, company_name: string|null, company_kind: string|null, company_logo_url: string|null, can_create_product: bool} */
    private function option(ScopeTypeEnum $type, string $id, string $name, ?Company $company = null, bool $canCreateProduct = false): array
    {
        return [
            'id' => $id,
            'type' => $type->value,
            'name' => $name,
            'company_id' => $company?->id,
            'company_name' => $company?->name,
            'company_kind' => $company?->kind->value,
            'company_logo_url' => $company !== null
                ? app(LogoStorageService::class)->url($company)
                : null,
            'can_create_product' => $canCreateProduct,
        ];
    }
}
