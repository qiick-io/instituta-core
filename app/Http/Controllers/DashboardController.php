<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\BrainArea;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainHealthService;
use App\Services\BrainSourcesService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use App\Services\GroupBrainScopesService;
use App\Services\InstanceHealthService;
use App\Services\SessionBootstrapService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first screen after sign-in: key numbers and short lists for the session perimeter.
 *
 * Copied from externa-core `DashboardController` (one view, no tabs yet). Like the brain
 * screens it is gated by the perimeter, not by a permission: a user without a perimeter
 * gets the empty state. Overview metrics are deferred as one Inertia group so the first
 * paint skips the repeated `withinPerimeter` aggregations.
 */
final class DashboardController extends Controller
{
    public function __construct(
        private readonly SessionBootstrapService $bootstrap,
        private readonly DashboardOverviewMetricsService $metrics,
        private readonly BrainHealthService $health,
        private readonly BrainSourcesService $sources,
        private readonly InstanceHealthService $instanceHealth,
        private readonly EffectivePermissionResolverService $permissions,
        private readonly GroupBrainScopesService $scopes,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $session = $this->bootstrap->forRequest($request);
        $perimeter = $session->perimeter;
        $instanceHealthProps = $this->permissions->isSuperAdmin($user)
            ? ['instanceHealth' => fn (): ?array => $this->instanceHealth->snapshot()]
            : [];

        if ($perimeter === null) {
            return Inertia::render('dashboard', ['hasPerimeter' => false, ...$instanceHealthProps]);
        }

        return Inertia::render('dashboard', [
            'hasPerimeter' => true,
            ...$instanceHealthProps,
            'canAddSource' => Gate::allows('create', [Source::class, $perimeter]),
            'sourceCreation' => fn () => $this->sources->creationOptions($perimeter),
            'firstSync' => fn () => $this->sources->firstSync($perimeter, $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY)),
            'contentStats' => Inertia::defer(fn (): array => $this->metrics->contentStats($perimeter), 'overview'),
            'areaCounts' => Inertia::defer(fn (): array => $this->metrics->areaCounts($perimeter), 'overview'),
            // Null hides the form: areas are managed where the whole organisation is selected.
            'manageableAreas' => Inertia::defer(fn (): ?array => $perimeter->scopeType === ScopeTypeEnum::Organisation
                && Gate::allows('manage', [BrainArea::class, $perimeter->scopeId]) ? ['organisation_id' => $perimeter->scopeId, 'areas' => $this->manageableAreas($user)] : null, 'overview'),
            'sources' => Inertia::defer(fn (): array => $this->metrics->sources($perimeter), 'overview'),
            'sourcesTotal' => Inertia::defer(fn (): int => $this->metrics->sourceCount($perimeter), 'overview'),
            'proposals' => Inertia::defer(fn (): array => $this->metrics->openProposals($perimeter), 'overview'),
            'apiKeys' => Inertia::defer(fn (): ?array => $this->metrics->apiKeys($user, now()), 'overview'),
            'latestActivity' => Inertia::defer(fn (): ?array => $this->metrics->latestActivity($user), 'overview'),
            // Owners tend the brain, so they see its health (#231).
            'health' => Inertia::defer(
                fn (): ?array => $perimeter->role === RoleEnum::Owner ? $this->health->check($perimeter) : null,
                'overview',
            ),
        ]);
    }

    /** @return list<array{key: string, name: string|null}> */
    private function manageableAreas(User $user): array
    {
        $names = $this->scopes->areaNamesFor($user);

        return array_map(static fn (string $area): array => ['key' => $area, 'name' => $names[$area] ?? null], $this->scopes->areasFor($user));
    }
}
