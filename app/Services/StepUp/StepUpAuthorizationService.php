<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\Company;
use App\Models\GitCredential;
use App\Models\OffboardingRequest;
use App\Models\ReviewDecisionSet;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;

/**
 * Refuses a challenge the caller could not use. The protected route still runs its own
 * middleware, form request and policy when the proof is consumed.
 */
final readonly class StepUpAuthorizationService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private SessionPerimeterService $sessions,
        private McpOAuthGrantService $grants,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /** Checks the live target before the browser is asked to confirm. */
    public function allowsRequest(Request $request, User $actor): bool
    {
        $name = (string) $request->route()?->getName();
        if (! $this->allowsPurpose($name, $actor)) {
            return false;
        }

        $passkey = $request->route('passkey');
        if ($name === 'passkey.destroy') {
            return Passkey::query()->whereKey($passkey instanceof Passkey ? $passkey->getKey() : $passkey)
                ->where('user_id', $actor->id)->exists();
        }

        if ($name === 'mcp-oauth.admin.grants.destroy') {
            return $this->canRevokeGrant($actor, (string) $request->route('organisationId'), (string) $request->route('grantId'));
        }

        $credential = $request->route('gitCredential');
        if ($name === 'integrations.git-credentials.update' || $name === 'integrations.git-credentials.destroy') {
            return $credential instanceof GitCredential
                && Gate::forUser($actor)->allows($name === 'integrations.git-credentials.update' ? 'update' : 'delete', $credential);
        }

        // A credential of another organisation is never offered a confirmation.
        $submitted = $request->input('git_credential_id');
        if (in_array($name, ['sources.store', 'repositories.store', 'repositories.update', 'sources.reconnect'], true) && is_string($submitted) && $submitted !== '') {
            $perimeter = $this->sessions->optionalPerimeter($request);
            $organisationId = $perimeter === null ? null : $this->scopeColumns->columnsFor($perimeter)[0];
            if (! Str::isUuid($submitted) || ! is_string($organisationId)
                || ! GitCredential::query()->whereKey($submitted)->where('organisation_id', $organisationId)->exists()) {
                return false;
            }
        }

        if ($name === 'review.decisions.confirm') {
            $decisionSet = $request->route('decisionSet');
            // Someone else's set looks like one that does not exist.
            abort_unless($decisionSet instanceof ReviewDecisionSet && $decisionSet->user_id === $actor->id, 404);

            return $decisionSet->isWaiting();
        }

        if (in_array($name, ['clients.export.store', 'clients.export.erase'], true)) {
            $company = $request->route('company');
            if (! $company instanceof Company || ! Gate::forUser($actor)->allows($name === 'clients.export.erase' ? 'delete' : 'update', $company)) {
                return false;
            }

            $offboarding = $request->route('offboarding');
            abort_if($name === 'clients.export.erase' && (! $offboarding instanceof OffboardingRequest || $offboarding->company_id !== $company->id), 404);

            return true;
        }

        if ($name === 'clients.export.download') {
            $company = $request->route('company');
            $offboarding = $request->route('offboarding');
            abort_unless($company instanceof Company && $offboarding instanceof OffboardingRequest
                && $offboarding->company_id === $company->id, 404);

            return Gate::forUser($actor)->allows('view', $company);
        }

        $edited = $request->route('source');
        if ($name === 'repositories.destroy') {
            return $edited instanceof Source && Gate::forUser($actor)->allows('delete', $edited);
        }
        if ($name === 'repositories.update' || $name === 'sources.reconnect') {
            return $edited instanceof Source && Gate::forUser($actor)->allows('update', $edited);
        }

        $target = $request->route('user');
        if ($name === 'users.sessions.destroy') {
            return $target instanceof User && Gate::forUser($actor)->allows('revokeSessions', $target);
        }

        $ability = match ($name) {
            'repositories.trust.update' => 'manageTrust',
            'repositories.personal-data.update' => 'managePersonalData',
            'sources.move' => 'move',
            default => null,
        };
        if ($ability === null) {
            return true;
        }

        $source = $request->route('source');
        $perimeter = $this->sessions->optionalPerimeter($request);

        return $source instanceof Source && $perimeter !== null
            && Gate::forUser($actor)->allows($ability, [$source, $perimeter]);
    }

    /** Mirrors the package's own checks so an outsider learns nothing from a challenge. */
    private function canRevokeGrant(User $actor, string $organisation, string $grantId): bool
    {
        if (! Str::isUuid($organisation) || ! Str::isUuid($grantId) || ! $this->grants->canManageOrganisation($actor, $organisation)) {
            return false;
        }

        $grant = $this->grants->findInOrganisation($organisation, $grantId);
        abort_if($grant === null || $grant->isRevoked, 404);

        return ! $this->grants->isProtectedUser($grant->userIdentifier);
    }

    /** Re-reads the permissions the named route declares, so a revoked role ends a pending confirmation. */
    public function allowsPurpose(string $purpose, User $actor): bool
    {
        $route = Route::getRoutes()->getByName($purpose);
        if ($route === null || ! $actor->is_active) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (str_starts_with($middleware, 'permission:') && ! $this->permissions->hasPermission($actor, substr($middleware, 11))) {
                return false;
            }

            if (str_starts_with($middleware, 'can:')) {
                $parts = explode(',', substr($middleware, 4), 2);
                // Abilities bound to a route parameter are checked by the route itself.
                if (isset($parts[1]) && class_exists($parts[1]) && ! Gate::forUser($actor)->allows($parts[0], $parts[1])) {
                    return false;
                }
            }
        }

        return true;
    }
}
