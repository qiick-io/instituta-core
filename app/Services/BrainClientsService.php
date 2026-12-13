<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Enums\CompanyKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\Company;
use App\Models\OffboardingRequest;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Policies\CompanyPolicy;
use App\Policies\ProductPolicy;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lists and authorises client companies for the agency portal (case 4).
 */
final class BrainClientsService
{
    /**
     * Organisation id when the user is an active person with an org-level owner grant.
     */
    public function ownerOrganisationIdFor(User $user): ?string
    {
        $principal = $user->principals()->useWritePdo()
            ->active()
            ->where('type', Principal::HUMAN_TYPE)
            ->orderBy('id')
            ->get()->first(fn (Principal $principal): bool => app(BrainGrantService::class)->availableFor($principal)->contains(
                static fn (BrainGrantData $grant): bool => $grant->role === RoleEnum::Owner
                && $grant->scopeType === ScopeTypeEnum::Organisation && $grant->areas === [] && $grant->pathPrefixes === [],
            ));

        return $principal?->organisation_id;
    }

    /**
     * Whether the user may manage this company as a client of their organisation.
     *
     * Used by {@see CompanyPolicy} / {@see ProductPolicy};
     * HTTP and Actions call Gate, not this helper directly.
     */
    public function canOwnerManage(User $user, Company $company): bool
    {
        return $company->kind === CompanyKindEnum::Client && $this->canManageProducts($user, $company);
    }

    /** Product management applies to both the own company and client companies. */
    public function canManageProducts(User $user, Company $company): bool
    {
        $organisationId = $this->ownerOrganisationIdFor($user);

        return $organisationId !== null && $this->visibleCompanies($user, $organisationId, BrainResourceRegistryService::MANAGE)
            ->whereKey($company->id)->exists();
    }

    /** @return Builder<Company> */
    public function visibleClients(User $user, string $organisationId, string $action = BrainResourceRegistryService::READ): Builder
    {
        return $this->visibleCompanies($user, $organisationId, $action)->client();
    }

    /** @return Builder<Company> */
    public function visibleCompanies(User $user, string $organisationId, string $action = BrainResourceRegistryService::READ): Builder
    {
        $query = Company::query()->where('organisation_id', $organisationId);
        $perimeter = $this->ownerPerimeter($user, $organisationId);

        return $perimeter === null ? $query->whereRaw('1 = 0') : app(BrainPerimeterQueryService::class)->restrict($query, $perimeter, $action);
    }

    public function ownerPerimeter(User $user, string $organisationId): ?PerimeterData
    {
        $principal = $user->principals()->useWritePdo()->active()->where('type', Principal::HUMAN_TYPE)
            ->where('organisation_id', $organisationId)->first();

        return $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisationId);
    }

    /**
     * @return array{
     *     is_owner: bool,
     *     own_companies: list<array{id: string, name: string}>,
     *     clients: list<array{
     *         id: string,
     *         name: string,
     *         slug: string,
     *         logo_url: string|null,
     *         latest_export_id: string|null,
     *         latest_export_status: string|null,
     *         products: list<array{id: string, name: string, slug: string}>
     *     }>
     * }
     */
    public function listFor(User $user): array
    {
        $organisationId = $this->ownerOrganisationIdFor($user);

        if ($organisationId === null) {
            return ['is_owner' => false, 'clients' => [], 'own_companies' => []];
        }

        $perimeter = $this->ownerPerimeter($user, $organisationId);

        if ($perimeter === null) {
            return ['is_owner' => false, 'clients' => [], 'own_companies' => []];
        }

        $products = app(BrainPerimeterQueryService::class)->restrict(Product::query(), $perimeter)->select('products.id');
        $clients = $this->visibleClients($user, $organisationId)
            ->with(['products' => fn ($query) => $query->whereIn('products.id', $products)->orderBy('name')])
            ->orderBy('name')
            ->get();

        $latestExports = OffboardingRequest::query()
            ->whereIn('company_id', $clients->pluck('id'))
            ->whereNotNull('export_path')
            ->orderByDesc('requested_at')
            ->get(['id', 'company_id', 'status'])
            ->unique('company_id')
            ->keyBy('company_id');

        /** @var list<array{id: string, name: string, slug: string, logo_url: string|null, latest_export_id: string|null, latest_export_status: string|null, products: list<array{id: string, name: string, slug: string}>}> $rows */
        $rows = [];
        foreach ($clients as $client) {
            /** @var list<array{id: string, name: string, slug: string}> $products */
            $products = [];
            foreach ($client->products as $product) {
                $products[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                ];
            }

            $latest = $latestExports->get($client->id);
            $status = $latest?->status;

            $rows[] = [
                'id' => $client->id,
                'name' => $client->name,
                'slug' => $client->slug,
                'logo_url' => app(LogoStorageService::class)->url($client),
                'latest_export_id' => $latest?->id,
                'latest_export_status' => $status instanceof OffboardingStatusEnum
                    ? $status->value
                    : null,
                'products' => $products,
            ];
        }

        $ownCompanies = $this->visibleCompanies($user, $organisationId, BrainResourceRegistryService::MANAGE)
            ->own()->orderBy('name')->get(['id', 'name'])
            ->map(static fn (Company $company): array => ['id' => $company->id, 'name' => $company->name])->all();

        return ['is_owner' => true, 'clients' => $rows, 'own_companies' => array_values($ownCompanies)];
    }
}
