<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Enums\CompanyKindEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Resolves the UI session perimeter from the signed-in user's person principal.
 *
 * Visible scopes are always computed fresh so a revoked seat or grant disappears on the next
 * request; {@see SessionBootstrapService} memos the result for the rest of the same request.
 */
final class SessionPerimeterService
{
    public const SESSION_SCOPE_TYPE = 'instituta.scope_type';

    public const SESSION_SCOPE_ID = 'instituta.scope_id';

    public function __construct(
        private readonly BrainRequestScopeService $perimeters,
        private readonly BrainGrantService $grants,
    ) {}

    public function personPrincipal(User $user): ?Principal
    {
        /** @var Principal|null $principal */
        $principal = $user->principals()
            ->active()
            ->where('type', Principal::HUMAN_TYPE)
            ->orderBy('id')
            ->first();

        return $principal;
    }

    /** The person's home organisation is independent of the currently selected company or product. */
    public function homeOrganisation(Request $request): ?Organisation
    {
        return app(SessionBootstrapService::class)->forRequest($request)->principal?->organisation()->first();
    }

    /**
     * Authenticated person principal + session scope, or null when the UI has no perimeter yet.
     * Aborts 401 when the request has no signed-in user.
     */
    public function optionalPerimeter(Request $request): ?PerimeterData
    {
        abort_unless($request->user() instanceof User, 401);

        return app(SessionBootstrapService::class)->forRequest($request)->perimeter;
    }

    /**
     * Same as {@see optionalPerimeter()} but aborts 404 when the session has no perimeter.
     */
    public function requirePerimeter(Request $request): PerimeterData
    {
        $perimeter = $this->optionalPerimeter($request);
        abort_unless($perimeter instanceof PerimeterData, 404);

        return $perimeter;
    }

    /**
     * @return array{perimeter: array<string, mixed>|null, scopes: list<array<string, mixed>>, label: string|null}
     */
    public function sharedPayload(Request $request): array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return [
                'perimeter' => null,
                'scopes' => [],
                'label' => null,
            ];
        }

        $principal = $this->personPrincipal($user);
        if ($principal === null) {
            return [
                'perimeter' => null,
                'scopes' => [],
                'label' => null,
            ];
        }

        $scopes = $this->visibleScopes($principal);
        $perimeter = $this->resolve($request, $principal, $scopes);

        return [
            'perimeter' => $perimeter?->toArray(),
            'scopes' => $scopes,
            'label' => $perimeter === null ? null : $this->labelFor($perimeter),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $scopes
     */
    public function resolve(Request $request, Principal $principal, array $scopes = []): ?PerimeterData
    {
        if ($scopes === []) {
            $scopes = $this->visibleScopes($principal);
        }

        if ($scopes === []) {
            return null;
        }

        $type = $request->session()->get(self::SESSION_SCOPE_TYPE);
        $id = $request->session()->get(self::SESSION_SCOPE_ID);

        if (is_string($type) && is_string($id) && $type !== '' && $id !== '') {
            try {
                $perimeter = $this->perimeterFor($principal, ScopeTypeEnum::from($type), $id);
                if ($perimeter !== null) {
                    return $perimeter;
                }
            } catch (InvalidArgumentException) {
                // Fall through to the first visible scope.
            }
        }

        $first = $scopes[0];
        $scopeType = ScopeTypeEnum::from((string) $first['scope_type']);
        $scopeId = (string) $first['scope_id'];
        $this->remember($request, $scopeType, $scopeId);

        return $this->perimeterFor($principal, $scopeType, $scopeId);
    }

    public function switchTo(Request $request, User $user, ScopeTypeEnum $scopeType, string $scopeId): PerimeterData
    {
        $principal = $this->personPrincipal($user);
        if ($principal === null) {
            throw new InvalidArgumentException('No active person principal.');
        }

        $perimeter = $this->perimeterFor($principal, $scopeType, $scopeId);
        if ($perimeter === null) {
            throw new InvalidArgumentException('Scope is outside the principal grants.');
        }

        $this->remember($request, $scopeType, $scopeId);

        return $perimeter;
    }

    /**
     * @return list<array{scope_type: string, scope_id: string, label: string, role: string, kind: string|null, logo_url: string|null}>
     */
    public function visibleScopes(Principal $principal): array
    {
        $scopes = [];

        foreach ($this->grants->availableFor($principal) as $grant) {
            $scopes[] = [
                'scope_type' => $grant->scopeType->value,
                'scope_id' => $grant->scopeId,
                'label' => $this->labelForGrant($grant),
                'role' => $grant->role->value,
                'kind' => null,
                'logo_url' => $this->logoUrlForScope($grant->scopeType, $grant->scopeId),
            ];

            if ($grant->scopeType === ScopeTypeEnum::Organisation && $grant->role->value === 'owner') {
                foreach ($this->childScopesUnderOrganisation($this->perimeters->fromGrant($principal, $grant)) as $child) {
                    $scopes[] = $child;
                }
            }
        }

        $unique = [];
        foreach ($scopes as $scope) {
            $key = $scope['scope_type'].':'.$scope['scope_id'];
            $unique[$key] = $scope;
        }

        return array_values($unique);
    }

    private function remember(Request $request, ScopeTypeEnum $scopeType, string $scopeId): void
    {
        $request->session()->put(self::SESSION_SCOPE_TYPE, $scopeType->value);
        $request->session()->put(self::SESSION_SCOPE_ID, $scopeId);
    }

    /**
     * The perimeter every grant covering the scope gives together (#334), or null when none does.
     */
    private function perimeterFor(Principal $principal, ScopeTypeEnum $scopeType, string $scopeId): ?PerimeterData
    {
        return $this->perimeters->forScope($principal, $scopeType, $scopeId);
    }

    /**
     * @return list<array{scope_type: string, scope_id: string, label: string, role: string, kind: string|null, logo_url: string|null}>
     */
    private function childScopesUnderOrganisation(PerimeterData $perimeter): array
    {
        $children = [];
        $logos = app(LogoStorageService::class);

        $queries = app(BrainPerimeterQueryService::class);
        $products = $queries->restrict(Product::query(), $perimeter)->select('products.id');
        $companies = $queries->restrict(Company::query(), $perimeter)
            ->where('organisation_id', $perimeter->scopeId)
            ->with(['products' => fn ($relation) => $relation->whereIn('products.id', $products)])
            ->orderBy('name')
            ->get()
            // Own company first so the switcher hierarchy reads organisation → own → clients.
            ->sortBy(fn (Company $company): array => [
                $company->kind === CompanyKindEnum::Own ? 0 : 1,
                $company->name,
            ])
            ->values();
        foreach ($companies as $company) {
            $children[] = [
                'scope_type' => ScopeTypeEnum::Company->value,
                'scope_id' => $company->id,
                'label' => $company->name,
                'role' => 'owner',
                'kind' => $company->kind->value,
                'logo_url' => $logos->url($company),
            ];

            foreach ($company->products as $product) {
                $children[] = [
                    'scope_type' => ScopeTypeEnum::Product->value,
                    'scope_id' => $product->id,
                    'label' => $company->name.' / '.$product->name,
                    'role' => 'owner',
                    'kind' => $company->kind->value,
                    // Product rows keep the package icon in the switcher; company logos stay on company rows.
                    'logo_url' => null,
                ];
            }
        }

        return $children;
    }

    /** Company scopes carry the clients-list logo URL; organisation and product rows do not. */
    private function logoUrlForScope(ScopeTypeEnum $scopeType, string $scopeId): ?string
    {
        if ($scopeType !== ScopeTypeEnum::Company) {
            return null;
        }

        $company = Company::query()->whereKey($scopeId)->first();

        return $company instanceof Company
            ? app(LogoStorageService::class)->url($company)
            : null;
    }

    private function labelForGrant(BrainGrantData $grant): string
    {
        return $this->labelForScope($grant->scopeType, $grant->scopeId) ?? $grant->scopeId;
    }

    /** Human-readable name of an already authorized scope. */
    public function labelFor(PerimeterData $perimeter): string
    {
        return $this->labelForScope($perimeter->scopeType, $perimeter->scopeId) ?? $perimeter->scopeId;
    }

    /** Resolve the name of a scope whose access has already been checked. */
    public function labelForScope(ScopeTypeEnum $scopeType, string $scopeId): ?string
    {
        $label = match ($scopeType) {
            ScopeTypeEnum::Organisation => Organisation::query()->whereKey($scopeId)->value('name'),
            ScopeTypeEnum::Company => Company::query()->whereKey($scopeId)->value('name'),
            ScopeTypeEnum::Product => Product::query()->whereKey($scopeId)->value('name'),
        };

        return is_string($label) && $label !== '' ? $label : null;
    }
}
