<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Company;
use App\Models\OffboardingRequest;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\ClientExportService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Gate;

/**
 * Runs a client-subtree export for an organisation owner (case 8 portal).
 */
final class ExportClientCompanyAction
{
    public function __construct(
        private readonly ClientExportService $exporter,
        private readonly SessionPerimeterService $sessions,
        private readonly BrainRequestScopeService $scopes,
    ) {}

    /**
     * @return array{path: string, request: OffboardingRequest, manifest: array<string, mixed>}
     */
    public function execute(User $user, Company $company, ?string $destination = null): array
    {
        Gate::forUser($user)->authorize('update', $company);

        $principal = $this->sessions->personPrincipal($user);
        $perimeter = $principal === null ? null : $this->scopes->forScope($principal, ScopeTypeEnum::Organisation, $company->organisation_id);
        abort_if($perimeter === null, 403);

        return $this->exporter->export($company, $perimeter, $destination, $user);
    }
}
